// Thin client for the Laravel API on sendtrack. Replaces the Firebase SDK:
// the browser never talks to the database or holds a provider secret.

export const API_URL = (import.meta.env.VITE_API_URL || "http://localhost:8000").replace(/\/$/, "");

const TOKEN_KEY = "tikooh_token";

export const tokenStore = {
  get: () => {
    try { return localStorage.getItem(TOKEN_KEY); } catch { return null; }
  },
  set: (t: string) => {
    try { localStorage.setItem(TOKEN_KEY, t); } catch { /* private mode */ }
  },
  clear: () => {
    try { localStorage.removeItem(TOKEN_KEY); } catch { /* private mode */ }
  },
};

export class ApiError extends Error {
  status: number;
  errors: Record<string, string[]>;
  data: any;

  constructor(status: number, message: string, errors: Record<string, string[]> = {}, data: any = null) {
    super(message);
    this.status = status;
    this.errors = errors;
    this.data = data;
  }

  /** First field error, else the message — what a toast should show. */
  get friendly(): string {
    const first = Object.values(this.errors)[0]?.[0];
    return first || this.message;
  }
}

type Body = Record<string, unknown> | FormData | undefined;

async function request<T>(method: string, path: string, body?: Body): Promise<T> {
  const headers: Record<string, string> = { Accept: "application/json" };
  const token = tokenStore.get();
  if (token) headers.Authorization = `Bearer ${token}`;

  let payload: BodyInit | undefined;
  if (body instanceof FormData) {
    payload = body;
  } else if (body !== undefined) {
    headers["Content-Type"] = "application/json";
    payload = JSON.stringify(body);
  }

  let res: Response;
  try {
    res = await fetch(`${API_URL}/api/${path.replace(/^\//, "")}`, { method, headers, body: payload });
  } catch {
    throw new ApiError(0, "Can't reach the server. Check your connection and try again.");
  }

  if (res.status === 204) return undefined as T;

  const data = await res.json().catch(() => ({}));

  if (!res.ok) {
    if (res.status === 401 && token) {
      tokenStore.clear();
      window.dispatchEvent(new Event("tikooh:logout"));
    }
    throw new ApiError(res.status, data.message || `Request failed (${res.status})`, data.errors || {}, data);
  }

  return data as T;
}

export const api = {
  get: <T = any>(path: string) => request<T>("GET", path),
  post: <T = any>(path: string, body?: Body) => request<T>("POST", path, body),
  put: <T = any>(path: string, body?: Body) => request<T>("PUT", path, body),
  delete: <T = any>(path: string) => request<T>("DELETE", path),
};

export const errorMessage = (e: unknown) =>
  e instanceof ApiError ? e.friendly : e instanceof Error ? e.message : "Something went wrong.";

/**
 * Whether the API behind this page has no such endpoint.
 *
 * The SPA ships through Vercel and the API through the server, so a browser
 * can hold a build newer than the API answering it. A screen that is simply
 * ahead of its endpoint should say so quietly rather than raise an error
 * nobody looking at it can act on.
 */
export const isMissingEndpoint = (e: unknown) => e instanceof ApiError && e.status === 404;


/**
 * Saves a file the API will only hand to a bearer token.
 *
 * A plain `<a download>` sends no Authorization header, so the server answers
 * 401 and the browser cheerfully saves the error page. Fetch it with the token,
 * hand the browser a blob instead, and let go of the object URL afterwards.
 */
export async function downloadFile(path: string, fallbackName: string): Promise<void> {
  const token = tokenStore.get();

  let res: Response;
  try {
    res = await fetch(`${API_URL}/api/${path.replace(/^\//, "")}`, {
      headers: { Accept: "text/csv", ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    });
  } catch {
    throw new ApiError(0, "Can't reach the server. Check your connection and try again.");
  }

  if (!res.ok) {
    const data = await res.json().catch(() => ({}));
    throw new ApiError(res.status, data.message || `Download failed (${res.status})`, data.errors || {}, data);
  }

  // The server names the file, but a cross-origin response only reveals the
  // header when it is explicitly exposed, so keep a name of our own ready.
  const named = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(res.headers.get("Content-Disposition") || "");
  const url = URL.createObjectURL(await res.blob());
  const link = document.createElement("a");

  link.href = url;
  link.download = decodeURIComponent(named?.[1] || fallbackName);
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}

export const kes = (n: number | string | null | undefined) =>
  `KES ${Number(n || 0).toLocaleString("en-KE", { maximumFractionDigits: 2 })}`;

/** Upcoming published events, flattened for cards on the public pages. */
export async function fetchPublicEvents(params: Record<string, string> = {}) {
  // per_page "all" walks every page (the server caps a page at 100).
  const all = params.per_page === "all";
  const base = { ...params, per_page: all ? "100" : params.per_page ?? "50" };
  const get = (page: number) => api.get<{ data: EventItem[]; last_page?: number }>(`public/events?${new URLSearchParams({ ...base, page: String(page) })}`);
  const first = await get(1);
  const rows = [...first.data];
  if (all) {
    for (let p = 2; p <= Math.min(first.last_page ?? 1, 30); p++) rows.push(...(await get(p)).data);
  }
  return rows.map((e) => {
    const live = (e.ticket_tiers || []).filter((t) => t.is_active && !t.is_hidden);
    const prices = live.map((t) => Number(t.price));

    // How many seats are genuinely left, for the card to say so. A tier with no
    // capacity is unlimited, so one of those means the event cannot run short
    // and no scarcity is claimed. Reserved seats are held, not sold, but they
    // are not on sale either, so they count against what is left.
    const capped = live.filter((t) => t.capacity != null && t.capacity > 0);
    const unlimited = live.length > 0 && capped.length < live.length;
    const capacity = capped.reduce((n, t) => n + Number(t.capacity), 0);
    const taken = capped.reduce((n, t) => n + Number(t.sold || 0) + Number(t.reserved || 0), 0);
    const remaining = unlimited || !capped.length ? null : Math.max(0, capacity - taken);

    return {
      id: e.uuid,
      title: e.title,
      price: prices.length ? Math.min(...prices) : 0,
      image: e.cover_url || "",
      images: e.cover_url ? [e.cover_url] : [],
      startDate: e.start_date,
      endDate: e.end_date || "",
      venue: e.location_name || "",
      location: [e.location_name, e.city].filter(Boolean).join(", "),
      city: e.city || "",
      eventType: e.event_type || "",
      host: e.host || "",
      link: `/e/${e.uuid}`,
      isPast: new Date(e.start_date) < new Date(),
      isFree: prices.length > 0 && Math.min(...prices) === 0,
      /** null when nothing caps the event, so "left" is never invented. */
      remaining,
      capacity: unlimited || !capped.length ? null : capacity,
      isSoldOut: remaining === 0,
    };
  });
}

/** What a public event card is given. */
export type PublicEvent = Awaited<ReturnType<typeof fetchPublicEvents>>[number];

// ── Shapes returned by the API ──────────────────────────────────────────────

export interface TicketTier {
  id: number;
  uuid: string;
  name: string;
  description?: string | null;
  price: string | number;
  capacity: number;
  sold: number;
  reserved?: number;
  is_active: boolean;
  is_hidden?: boolean;
  max_per_order?: number;
  min_per_order?: number;
  sales_start_at?: string | null;
  sales_end_at?: string | null;
}

export interface EventItem {
  id: number;
  uuid: string;
  title: string;
  slug: string;
  description?: string | null;
  host?: string | null;
  event_type?: string | null;
  start_date: string;
  end_date?: string | null;
  location_name?: string | null;
  city?: string | null;
  location_map_link?: string | null;
  status: "draft" | "published" | "live" | "ended" | "archived";
  is_public: boolean;
  cover_url?: string | null;
  currency: string;
  ticket_tiers?: TicketTier[];
  attendees_count?: number;
}

export interface AuthUser {
  id: number;
  name: string;
  email: string;
  role: "super_admin" | "organizer" | "staff" | "exhibitor" | "attendee";
  phone?: string | null;
  tenant: { uuid: string; organization_name: string; slug: string; package: string } | null;
}
