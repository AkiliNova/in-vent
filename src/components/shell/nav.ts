import {
  LayoutDashboard, CalendarDays, Users, ScanLine, QrCode, Tag, Megaphone, Wallet, Building2,
  ShieldCheck, Inbox, BookOpen, SlidersHorizontal, UserCog, Receipt, MessageSquareQuote, type LucideIcon,
} from "lucide-react";
import type { AuthUser } from "@/lib/api";

export interface NavItem {
  href: string;
  label: string;
  icon: LucideIcon;
  /** Words the command palette also matches. */
  keywords?: string;
  /** Pages that work on the event chosen in the top-bar switcher. */
  eventScoped?: boolean;
}

export interface NavGroup { label: string; items: NavItem[] }

const eventItems: NavItem[] = [
  { href: "/events", label: "Events", icon: CalendarDays, keywords: "create edit publish tickets tiers" },
  { href: "/guests", label: "Guests", icon: Users, keywords: "attendees registrations list", eventScoped: true },
  { href: "/scanner", label: "Check-in scanner", icon: ScanLine, keywords: "scan qr gate door check in", eventScoped: true },
  { href: "/register", label: "Door registration", icon: QrCode, keywords: "walk in on-site cash complimentary", eventScoped: true },
  { href: "/promo-codes", label: "Promo codes", icon: Tag, keywords: "discount coupon", eventScoped: true },
];

/** Sidebar, mobile drawer and command palette all read from here. */
export function navFor(user: AuthUser | null): NavGroup[] {
  if (user?.role === "super_admin") {
    return [
      { label: "Home", items: [{ href: "/admin", label: "Overview", icon: LayoutDashboard, keywords: "dashboard home stats" }] },
      { label: "Events", items: eventItems },
      { label: "Engage", items: [
        { href: "/campaigns", label: "Campaigns", icon: Megaphone, keywords: "sms email bulk contacts message" },
        { href: "/admin/messages", label: "Message log", icon: Inbox, keywords: "sent emails sms delivery" },
      ] },
      { label: "Money", items: [
        { href: "/admin/payments", label: "Payments", icon: Receipt, keywords: "orders transactions references receipt mpesa kopokopo till reconcile trace" },
        { href: "/admin/payouts", label: "Payouts", icon: ShieldCheck, keywords: "withdrawals mpesa b2c" },
      ] },
      { label: "Platform", items: [
        { href: "/admin/organisers", label: "Organisers", icon: Building2, keywords: "tenants accounts merchants" },
        { href: "/admin/feedback", label: "Organiser feedback", icon: MessageSquareQuote, keywords: "survey score nps verdict experience happy unhappy churn" },
        { href: "/admin/blog", label: "Blog", icon: BookOpen, keywords: "posts articles" },
        { href: "/admin/settings", label: "Settings", icon: SlidersHorizontal, keywords: "sms email mpesa config" },
      ] },
    ];
  }

  // Door staff (ushers): the gate only. The API refuses them everything else.
  if (user?.role === "staff") {
    return [
      { label: "At the door", items: eventItems.filter((i) => STAFF_PAGES.includes(i.href)) },
      // "I paid already" is a door question, so the answer belongs at the door.
      { label: "Money", items: [
        { href: "/sales", label: "Check a payment", icon: Receipt, keywords: "did they pay mpesa receipt code phone number transaction" },
      ] },
    ];
  }

  return [
    { label: "Home", items: [{ href: "/dashboard", label: "Dashboard", icon: LayoutDashboard, keywords: "home overview" }] },
    { label: "Events", items: eventItems },
    { label: "Engage", items: [{ href: "/campaigns", label: "Campaigns", icon: Megaphone, keywords: "sms email bulk contacts message" }] },
    { label: "Money", items: [
      { href: "/sales", label: "Sales", icon: Receipt, keywords: "transactions payments orders mpesa receipt code phone number did they pay check buyer" },
      { href: "/payouts", label: "Wallet", icon: Wallet, keywords: "balance withdraw payouts" },
    ] },
    { label: "Account", items: [
      { href: "/settings", label: "Business settings", icon: Building2, keywords: "profile payout number" },
      { href: "/team", label: "Team", icon: UserCog, keywords: "users staff ushers logins invite organiser password" },
    ] },
  ];
}

/** Pages door staff can use; the rest send them to the scanner. */
export const STAFF_PAGES = ["/scanner", "/guests", "/register", "/sales"];

export const homeFor = (user: AuthUser | null) =>
  user?.role === "super_admin" ? "/admin" : user?.role === "staff" ? "/scanner" : "/dashboard";
