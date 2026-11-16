<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TeamService;
use App\Support\TenantContext;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who can sign in to an organiser account.
 *  - Organisers manage their own team (team, team/{user}).
 *  - Platform admins manage any organiser's (admin/organisers/{tenant}/team, admin/team/{user}).
 *  - Anyone can ask for a reset link and use it (auth/forgot-password, auth/reset-password).
 */
class TeamController extends Controller
{
    public function __construct(protected TeamService $team) {}

    // ── Organiser: their own account ────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => TeamService::list($request->user()->tenant_id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = Tenant::findOrFail($request->user()->tenant_id);

        return response()->json(TeamService::present($this->team->create($tenant, $this->validateNew($request))), 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->ownTeam($request, $user);
        $data = $this->validateChange($request);

        if ($user->is($request->user()) && (($data['is_active'] ?? true) === false || ($data['role'] ?? $user->role) !== $user->role)) {
            throw ValidationException::withMessages(['role' => ["You can't change your own access. Ask another organiser."]]);
        }

        return response()->json(TeamService::present($this->team->update($user, $data)));
    }

    public function password(Request $request, User $user): JsonResponse
    {
        $this->ownTeam($request, $user);
        $this->team->setPassword($user, $request->validate(['password' => ['required', 'string', 'min:8']])['password']);

        return response()->json(['message' => "Password set. Share it with {$user->name} privately."]);
    }

    public function invite(Request $request, User $user): JsonResponse
    {
        $this->ownTeam($request, $user);
        $this->team->sendLink($user, $user->password === null ? 'invite' : 'reset');

        return response()->json(['message' => "Sent a link to {$user->email}."]);
    }

    // ── Platform admin: any organiser ───────────────────────────────────────

    public function adminIndex(int $tenant): JsonResponse
    {
        return TenantContext::withoutScoping(fn () => response()->json(['data' => TeamService::list(Tenant::findOrFail($tenant)->id)]));
    }

    public function adminStore(Request $request, int $tenant): JsonResponse
    {
        $model = Tenant::findOrFail($tenant);

        return response()->json(TeamService::present($this->team->create($model, $this->validateNew($request))), 201);
    }

    public function adminUpdate(Request $request, User $user): JsonResponse
    {
        $this->organiserMember($user);

        return response()->json(TeamService::present($this->team->update($user, $this->validateChange($request))));
    }

    public function adminPassword(Request $request, User $user): JsonResponse
    {
        $this->organiserMember($user);
        $this->team->setPassword($user, $request->validate(['password' => ['required', 'string', 'min:8']])['password']);

        return response()->json(['message' => "Password set for {$user->email}."]);
    }

    public function adminInvite(User $user): JsonResponse
    {
        $this->organiserMember($user);
        $this->team->sendLink($user, $user->password === null ? 'invite' : 'reset');

        return response()->json(['message' => "Sent a link to {$user->email}."]);
    }

    // ── Public: forgotten password ──────────────────────────────────────────

    public function forgot(Request $request): JsonResponse
    {
        $email = strtolower(trim($request->validate(['email' => ['required', 'email']])['email']));
        $user = User::where('email', $email)->where('is_active', true)->first();

        // Same answer whether or not the account exists, so this can't be
        // used to find out who has one. The broker throttles repeat requests.
        if ($user && ! Password::broker('users')->getRepository()->recentlyCreatedToken($user)) {
            $this->team->sendLink($user, 'reset');
        }

        return response()->json(['message' => "If {$email} has a Tikooh account, we've emailed a link to reset the password."]);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'invite' => ['sometimes', 'boolean'],
        ]);

        $status = Password::broker(! empty($data['invite']) ? 'invites' : 'users')->reset(
            ['email' => strtolower(trim($data['email'])), 'token' => $data['token'], 'password' => $data['password']],
            function (User $user, string $password) {
                $user->forceFill(['password' => Hash::make($password), 'email_verified_at' => $user->email_verified_at ?? now()])->save();
                $user->tokens()->delete();
                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'token' => ['This link has expired or was already used. Ask for a new one.'],
            ]);
        }

        return response()->json(['message' => 'Password saved. You can sign in now.']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    protected function validateNew(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'phone' => ['nullable', 'string', 'max:32'],
            'role' => ['required', Rule::in(TeamService::ROLES)],
            // Leave blank to email them a link to choose their own.
            'password' => ['nullable', 'string', 'min:8'],
        ], ['email.unique' => 'Someone already signs in with this email.']);
    }

    protected function validateChange(Request $request): array
    {
        return $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'role' => ['sometimes', Rule::in(TeamService::ROLES)],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /** Organisers only touch their own account's people (404, not 403: don't confirm they exist). */
    protected function ownTeam(Request $request, User $user): void
    {
        abort_unless($user->tenant_id !== null && $user->tenant_id === $request->user()->tenant_id, 404);
    }

    /** Admin screens manage organiser teams, never platform admins or guests. */
    protected function organiserMember(User $user): void
    {
        abort_unless($user->tenant_id !== null && in_array($user->role, TeamService::ROLES, true), 404);
    }
}
