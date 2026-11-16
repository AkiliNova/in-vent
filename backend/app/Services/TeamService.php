<?php

namespace App\Services;

use App\Mail\AccountMail;
use App\Models\ActivityLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Request;
use Illuminate\Validation\ValidationException;

/**
 * The people who can sign in to an organiser account. Used by platform
 * admins (any organiser) and by organisers (their own account), so the
 * rules live here once: who can be added, and never locking an account out.
 */
class TeamService
{
    /** Roles that can be given to an organiser's team. */
    public const ROLES = [User::ROLE_ORGANIZER, User::ROLE_STAFF];

    /** Columns the team screens show. */
    public static function list(int $tenantId): array
    {
        return User::where('tenant_id', $tenantId)->orderByDesc('is_active')->orderBy('id')
            ->get(['id', 'name', 'email', 'phone', 'role', 'is_active', 'password', 'created_at', 'last_login_at'])
            ->map(fn (User $u) => self::present($u))->all();
    }

    public static function present(User $u): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone,
            'role' => $u->role, 'is_active' => (bool) $u->is_active,
            // Invited but hasn't chosen a password yet.
            'pending' => $u->password === null,
            'created_at' => $u->created_at, 'last_login_at' => $u->last_login_at,
        ];
    }

    /**
     * @param  array{name: string, email: string, role: string, phone?: ?string, password?: ?string}  $data
     *         With a password the person can sign in straight away; without one
     *         they get an email link to choose their own.
     */
    public function create(Tenant $tenant, array $data): User
    {
        $user = User::create([
            'tenant_id' => $tenant->id,
            'name' => $data['name'],
            'email' => strtolower(trim($data['email'])),
            'phone' => $data['phone'] ?? null,
            'role' => $data['role'],
            'password' => $data['password'] ?? null,
            'is_active' => true,
        ]);

        if (empty($data['password'])) {
            $this->sendLink($user, 'invite');
        }

        $this->log('team_member_added', $user, "{$user->name} <{$user->email}> as {$user->role}");

        return $user;
    }

    /** @param  array{name?: string, phone?: ?string, role?: string, is_active?: bool}  $data */
    public function update(User $user, array $data): User
    {
        $demoting = isset($data['role']) && $data['role'] !== User::ROLE_ORGANIZER && $user->role === User::ROLE_ORGANIZER;
        $deactivating = array_key_exists('is_active', $data) && ! $data['is_active'] && $user->is_active;

        if (($demoting || $deactivating) && $user->role === User::ROLE_ORGANIZER) {
            $this->guardLastOrganizer($user);
        }

        $user->fill($data)->save();

        // A deactivated account, or one that lost access, signs out everywhere.
        if ($deactivating || $demoting) {
            $user->tokens()->delete();
        }

        $this->log(match (true) {
            $deactivating => 'team_member_deactivated',
            array_key_exists('is_active', $data) && $data['is_active'] => 'team_member_reactivated',
            isset($data['role']) => 'team_member_role_changed',
            default => 'team_member_updated',
        }, $user, json_encode(array_diff_key($data, ['password' => 1])));

        return $user;
    }

    public function setPassword(User $user, string $password): void
    {
        $user->forceFill(['password' => Hash::make($password)])->save();
        $user->tokens()->delete();
        $this->log('team_member_password_set', $user, $user->email);
    }

    /**
     * Email a link to choose a password. "invite" for someone new (valid for
     * days, so it survives a weekend); "reset" for a forgotten password.
     */
    public function sendLink(User $user, string $kind): void
    {
        $broker = $kind === 'invite' ? 'invites' : 'users';
        $token = Password::broker($broker)->createToken($user);

        $url = rtrim((string) config('app.frontend_url'), '/').'/reset-password?'.http_build_query(array_filter([
            'token' => $token,
            'email' => $user->email,
            'invite' => $kind === 'invite' ? '1' : null,
        ]));

        Mail::to($user->email)->send(new AccountMail($user, $kind, $url, Auth::user()?->name));

        if (Auth::check()) {
            $this->log($kind === 'invite' ? 'team_member_invited' : 'team_member_reset_sent', $user, $user->email);
        }
    }

    /** An organiser account must always keep someone who can run it. */
    protected function guardLastOrganizer(User $user): void
    {
        $others = User::where('tenant_id', $user->tenant_id)->whereKeyNot($user->id)
            ->where('role', User::ROLE_ORGANIZER)->where('is_active', true)->exists();

        if (! $others) {
            throw ValidationException::withMessages([
                'role' => ['This is the only active organiser on the account. Add or promote another organiser first.'],
            ]);
        }
    }

    /** Logged against the organiser's account, even when an admin did it. */
    protected function log(string $action, User $subject, ?string $description): void
    {
        $actor = Auth::user();

        ActivityLog::create([
            'tenant_id' => $subject->tenant_id,
            'user_id' => $actor?->id,
            'subject_type' => User::class,
            'subject_id' => $subject->id,
            'action' => $action,
            'description' => $description,
            'ip_address' => Request::ip(),
            'user_agent' => substr((string) Request::userAgent(), 0, 255),
        ]);
    }
}
