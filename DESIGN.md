---
name: RMPH Clearance
description: Integrated Patient Discharge & Verification Portal for Roxas Memorial Provincial Hospital (Province of Capiz).
colors:
  clinical-teal: "#0d9488"
  clinical-teal-hover: "#0f766e"
  clinical-teal-deep: "#115e59"
  clinical-teal-tint: "#f0fdfa"
  midnight-slate: "#0f172a"
  slate-surface: "#1e293b"
  ward-canvas: "#f1f5f9"
  portal-canvas: "#f8fafc"
  surface-white: "#ffffff"
  field-surface: "#f8fafc"
  border-subtle: "#e2e8f0"
  border-input: "#cbd5e1"
  ink-primary: "#0f172a"
  ink-body: "#334155"
  ink-muted: "#64748b"
  status-cleared: "#059669"
  status-cleared-tint: "#ecfdf5"
  status-pending: "#d97706"
  status-pending-tint: "#fffbeb"
  status-alert: "#e11d48"
  status-alert-tint: "#fff1f2"
  status-info: "#0284c7"
typography:
  display:
    fontFamily: "Figtree, ui-sans-serif, system-ui, sans-serif"
    fontSize: "2.25rem"
    fontWeight: 800
    lineHeight: 1.15
    letterSpacing: "-0.025em"
  headline:
    fontFamily: "Figtree, ui-sans-serif, system-ui, sans-serif"
    fontSize: "1.25rem"
    fontWeight: 700
    lineHeight: 1.3
    letterSpacing: "-0.015em"
  title:
    fontFamily: "Figtree, ui-sans-serif, system-ui, sans-serif"
    fontSize: "1rem"
    fontWeight: 700
    lineHeight: 1.4
    letterSpacing: "0em"
  body:
    fontFamily: "Figtree, ui-sans-serif, system-ui, sans-serif"
    fontSize: "0.875rem"
    fontWeight: 500
    lineHeight: 1.5
    letterSpacing: "0em"
  label:
    fontFamily: "Figtree, ui-sans-serif, system-ui, sans-serif"
    fontSize: "0.75rem"
    fontWeight: 700
    lineHeight: 1.3
    letterSpacing: "0.05em"
  micro:
    fontFamily: "Figtree, ui-sans-serif, system-ui, sans-serif"
    fontSize: "0.6875rem"
    fontWeight: 700
    lineHeight: 1.3
    letterSpacing: "0.04em"
  mono:
    fontFamily: "ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace"
    fontSize: "0.75rem"
    fontWeight: 600
    lineHeight: 1.4
    letterSpacing: "0em"
rounded:
  sm: "6px"
  md: "8px"
  lg: "12px"
  xl: "16px"
  pill: "9999px"
spacing:
  xs: "4px"
  sm: "8px"
  md: "16px"
  lg: "24px"
  xl: "32px"
components:
  button-primary:
    backgroundColor: "{colors.clinical-teal}"
    textColor: "{colors.surface-white}"
    rounded: "{rounded.md}"
    padding: "8px 16px"
  button-primary-hover:
    backgroundColor: "{colors.clinical-teal-hover}"
  button-secondary:
    backgroundColor: "{colors.surface-white}"
    textColor: "{colors.ink-body}"
    rounded: "{rounded.md}"
    padding: "8px 16px"
  button-danger:
    backgroundColor: "{colors.status-alert}"
    textColor: "{colors.surface-white}"
    rounded: "{rounded.md}"
    padding: "8px 16px"
  input-field:
    backgroundColor: "{colors.field-surface}"
    textColor: "{colors.ink-primary}"
    rounded: "{rounded.md}"
    padding: "8px 12px"
  card-queue:
    backgroundColor: "{colors.surface-white}"
    textColor: "{colors.ink-primary}"
    rounded: "{rounded.lg}"
    padding: "20px"
  badge-status:
    backgroundColor: "{colors.status-cleared-tint}"
    textColor: "{colors.status-cleared}"
    rounded: "{rounded.pill}"
    padding: "2px 10px"
  nav-bar:
    backgroundColor: "{colors.midnight-slate}"
    textColor: "{colors.surface-white}"
    padding: "12px 24px"
---

# Design System: RMPH Clearance

## Overview

**Creative North Star: "The Clinical Dispatch Board"**

RMPH Clearance is an Operate-first clinical coordination portal designed for rapid discharge handoffs across wards, ancillary cost centers, Billing & Claims, and administration at Roxas Memorial Provincial Hospital (Province of Capiz). Every surface prioritizes immediate queue scanability, unambiguous department sign-off states, and dependable real-time visibility over decorative ornament.

The system pairs a calm, high-contrast operational slate canvas with clinical teal interactive controls and tightly reserved semantic status colors. Information density serves clinical speed: clerks and nurses see patient identifiers, wait times, and pending cost centers at a glance without fighting visual noise, oversized hero framing, or competing color schemes.

Visual restraint is essential in a hospital workstation environment. We explicitly reject decorative clutter, loud alert animations on passive status indicators, unstyled framework defaults, and opaque technical error text.

**Key Characteristics:**
- Calm operational slate canvases paired with clinical teal primary actions and high-contrast typography.
- Flat, crisp-bordered surfaces at rest so elevated dialogs and active popovers stand out immediately.
- Strict semantic separation between brand navigation (`midnight-slate` and `clinical-teal`) and clinical queue state (`status-cleared`, `status-pending`, `status-alert`).
- Dual-environment typography pairing geometric sans-serif prose (`Figtree`) with tabular monospace encounter and hospital codes.
- Purposeful bilingual and high-contrast display adaptation for the public `/tv-queue` ER waiting-area screen and half-sheet landscape `F07` printouts.

## Colors

The palette anchors operational workspaces on crisp white cards over cool slate surfaces, reserving saturated color strictly for primary actions and clinical status feedback.

### Primary
- **Clinical Teal** (`#0d9488`): Primary action buttons (`Clear Department`, `Route Clearance`, `Save Changes`), active navigation bottom-bar border, Inertia load progress indicator, and primary focus rings.
- **Clinical Teal Hover** (`#0f766e`): Hover state for primary buttons and interactive primary links.
- **Clinical Teal Deep** (`#115e59`): Active/pressed state for primary actions and deep accent emphasis.
- **Clinical Teal Tint** (`#f0fdfa`): Soft surface highlight for selected toggles (e.g., `Clear in OR`) and active sidebar workspace pills.

### Neutral
- **Midnight Slate** (`#0f172a`): Top navigation bar (`PortalLayout`), TV display canvas (`/tv-queue`), login portal hero panel, and primary heading ink (`ink-primary`).
- **Slate Surface** (`#1e293b`): Elevated containers on dark surfaces (user status pill in navigation, TV queue patient cards, clock readout).
- **Ward Canvas** (`#f1f5f9`) & **Portal Canvas** (`#f8fafc`): Workspace backgrounds behind white operational cards, establishing clear figure-ground contrast without heavy shadows.
- **Pure Surface** (`#ffffff`): Operational queue cards, tables, modals, and secondary buttons.
- **Field Surface** (`#f8fafc`): Resting input field background (`TextInput`) that shifts to pure white on focus.
- **Subtle Border** (`#e2e8f0`) & **Input Border** (`#cbd5e1`): 1px structural boundaries separating cards, table rows, modal headers, and form controls.
- **Body Slate** (`#334155`) & **Muted Slate** (`#64748b`): Secondary labels, timestamps, metadata captions, and helper copy.

### Semantic Status
- **Status Cleared** (`#059669` on `#ecfdf5`): Completed cost-center sign-offs, `Cleared` badges, and `Already Routed` confirmations.
- **Status Pending** (`#d97706` on `#fffbeb`): In-progress stations, `Pending` queue tags, pending remark banners, and reroute warnings.
- **Status Alert** (`#e11d48` on `#fff1f2`): Destructive confirmations, `Cancelled` or `Delayed` SLA states, required field markers, and OECB/outstanding balance warnings.
- **Status Info** (`#0284c7`): Oxygen remarks callouts and NICU clearance toggles.

**The Single-Signal Status Rule.** Never mix decorative color into neutral badges or use `clinical-teal` to represent `Pending` or `Delayed` states. Teal means action or readiness; emerald means cleared; amber means waiting; rose means blocked, delayed, or destructive.

## Typography

**Display & Body Font:** `Figtree` (`Figtree, ui-sans-serif, system-ui, sans-serif`, loaded in weights 400 through 900)
**Label / Identifier Font:** `ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace`

**Character:** Figtree provides clean, open counters for fast scanning of patient names and department names on clinical displays, while tabular monospace isolates hospital numbers, iHOMIS `enccode` strings, and currency/turnaround numbers from prose.

### Hierarchy
- **Display** (`800` ExtraBold, `2.25rem` / `36px`, line-height `1.15`, tracking `-0.025em`): Login portal masthead and large TV display patient callouts (`/tv-queue` scales up to `2.25rem`–`3rem`).
- **Headline** (`700` Bold, `1.25rem` / `20px`, line-height `1.3`, tracking `-0.015em`): Station titles (`Emergency Room`, `Pharmacy`), section headers, and modal titles (`1.125rem`–`1.25rem`).
- **Title** (`700` Bold, `1rem` / `16px`, line-height `1.4`): Patient names on queue cards and card subheaders.
- **Body** (`500` Medium, `0.875rem` / `14px`, line-height `1.5`): Form inputs, remarks, modal descriptions, and table cell values.
- **Label** (`700` Bold, `0.75rem` / `12px`, line-height `1.3`, tracking `0.05em`, uppercase): Form field labels, table column headers, and standard badges.
- **Dense Micro-Label** (`700` Bold, `0.6875rem` / `11px`, line-height `1.3`, tracking `0.04em`): Multi-column table headers, compact station tiles, and queue metadata badges.
- **Mono** (`600` SemiBold, `0.75rem` / `12px`, line-height `1.4`): `enccode`, `hospital_number`, timestamps (`Asia/Manila`), and financial/duration values (`tabular-nums`).

**The Monospace Identifier Rule.** Encounter codes (`enccode`), hospital numbers, and duration/financial readouts always render in monospace or `tabular-nums` so columns align vertically and digits (`0`/`O`, `1`/`l`) never misread.

## Layout

Workspaces operate inside a full-width flex shell (`min-h-screen`) beneath a sticky or top-anchored `PortalLayout` header (`12px 24px` padding).

- **Two-Column Operational Split:** Ward intake (`Ward.jsx`) and dual-role Cost Center routing (`CostCenterWardRoutingWorkspace.jsx`) pair a fixed-width intake sidebar (`320px` / `w-80` on `md`/`lg` viewports) with a fluid queue workspace (`flex-1 min-w-0`) separated by a `24px` (`gap-6`) gutter.
- **Tabbed Dashboard Workspaces:** Billing, Cost Center, Admin, and Supervisor portals use clean full-width tab bars or compact left rail menus (`24px` outer padding, `16px`–`24px` card spacing) with client-side or server-backed search bars directly above data tables.
- **Print & TV Surfaces:** `PrintF07.jsx` targets half-sheet landscape (`8.5in x 5.5in`, `0.15in` print margin) in `font-serif` high-contrast black-on-white; `TvDisplay.jsx` uses a 2-column responsive grid (`grid-cols-1 lg:grid-cols-2 gap-6`) on `midnight-slate` for distant legibility.
- **Spacing Rhythm:** Built on a `4px` base unit (`4px`, `8px`, `16px`, `24px`, `32px`). Card interiors consistently use `20px` (`p-5`) to `24px` (`p-6`) padding; form stacks use `16px` (`space-y-4`) to `20px` (`space-y-5`) vertical rhythm.

## Elevation & Depth

Surfaces are **flat by default** and rely on crisp `1px` borders (`#e2e8f0`) over tonal canvas separation (`#f1f5f9` vs. `#ffffff`) rather than heavy drop shadows. Elevation is reserved strictly for interactive overlays and active focus states.

### Shadow Vocabulary
- **Card Rest** (`box-shadow: 0 1px 2px 0 rgba(15, 23, 42, 0.05)`): Subtle crisp lift on white operational cards and buttons over slate canvases.
- **Navigation Bar** (`box-shadow: 0 4px 6px -1px rgba(15, 23, 42, 0.1)`): Grounds the `midnight-slate` top bar above scrolling content.
- **Modal Overlay** (`box-shadow: 0 25px 50px -12px rgba(15, 23, 42, 0.25)`): Deep separation for Headless UI `Modal` and `ConfirmDialog` panels over a `rgba(15, 23, 42, 0.6)` blurred backdrop (`backdrop-blur-sm`).

**The Flat-By-Default Rule.** Queue cards, tables, and form containers rest flat with `1px` `#e2e8f0` borders. Reserve strong elevation (`shadow-2xl`) and backdrop blur for modals (`z-[100]` to `z-[400]`) and floating toast notifications (`z-[200]`).

## Shapes

The geometry uses clean, approachable, precision-rounded rectangles (`8px` and `12px`) paired with full pills (`9999px`) for compact status indicators.

- **Containers & Cards:** `12px` radius (`rounded-xl`) on primary cards, panels, and modal containers (`EditTransactionModal`, `ConfirmDialog`).
- **Controls & Inputs:** `8px` radius (`rounded-lg`) on buttons, text inputs, selects, and inline alert callouts.
- **Badges & Avatars:** `9999px` pill radius (`rounded-full`) for station status chips, active counts, user badges, and institution seal frames.
- **Structural Accents:** Full-width `4px` bottom teal border (`border-b-4 border-teal-500`) anchors the top navigation bar; avoid thick left-side accent borders (`border-l-4`) on content cards.

## Components

### Buttons
- **Shape:** Gently rounded (`8px` radius).
- **Primary (`PrimaryButton`):** `clinical-teal` (`#0d9488`) fill with crisp white uppercase bold `12px` text (`padding: 8px 16px`, `letter-spacing: 0.05em`).
- **Hover / Focus:** Shifts to `clinical-teal-hover` (`#0f766e`) with a `2px` `clinical-teal` focus ring and `2px` offset. Disabled state drops to `opacity: 0.5` with `cursor-not-allowed`.
- **Secondary (`SecondaryButton`):** Pure white (`#ffffff`) fill, `1px` `#cbd5e1` border, `ink-body` (`#334155`) text, shifts to `#f8fafc` on hover.
- **Danger (`DangerButton` / Destructive Confirm):** `status-alert` (`#e11d48`) fill with white bold text and rose focus ring, reserved for cancellations, deletions, and destructive overrides.

### Chips & Status Pills
- **Style:** Full pill (`9999px`) with `1px` matching semantic border (`emerald-200`, `amber-200`, `rose-200`, or `teal-200`) and `11px`–`12px` bold label text.
- **State:** Interactive filter chips invert to solid `clinical-teal` or `midnight-slate` fill with white text when selected.

### Cards / Containers
- **Corner Style:** `12px` (`rounded-xl`) on dashboard panels and queue cards; `16px` (`rounded-2xl`) on TV display callout cards and large edit modals.
- **Background:** `#ffffff` on light operational portals; `#1e293b` on `/tv-queue`.
- **Shadow Strategy:** Minimal `shadow-sm` at rest, crisp `border` transition on hover/highlight (`ring-2 ring-teal-500` when scrolled to via `View in Queue`).
- **Border:** `1px solid #e2e8f0` (or `border-amber-300` / `border-emerald-200` when signaling active remarks or cleared state).
- **Internal Padding:** `20px` (`p-5`) on compact cards, `24px` (`p-6`) on primary panels and modal bodies.

### Inputs / Fields
- **Style:** `1px solid #cbd5e1` stroke, `#f8fafc` (`field-surface`) fill, `8px` radius, `8px 12px` padding, `14px` text.
- **Focus:** Shifts background to `#ffffff`, border to `#0d9488`, and applies a `2px` `#0d9488` focus ring.
- **Read-Only / Disabled:** Transparent or muted slate fill with `cursor-default` for iHOMIS-locked fields (like looked-up `Patient Name`) so staff distinguish auto-fetched fields from editable inputs.

### Navigation
- **Style:** Full-width `midnight-slate` (`#0f172a`) top bar with `4px` bottom `clinical-teal` accent, white/teal wordmark alongside Capiz & RMPH seals, uppercase user pill, and outlined `Log Out` button.
- **Active / Tab Treatment:** Portal sub-navigation uses rounded teal-tinted pills (`bg-teal-50 text-teal-800 ring-1 ring-teal-200`) rather than heavy side borders.

### Station Clearance Pill & Queue Card (Signature Component)
Each routed patient card in Ward, Cost Center, Billing, and Supervisor views renders a scannable horizontal strip of department clearance pills alongside encounter metadata and pending remarks. Cleared stations display a solid emerald check state; pending stations display amber wait timers or pending remark summaries (`Department: Remark`); conditional stations (`OR`, `LR/DR`, `HDU`, `NICU`, `Credit and Collection`) appear dynamically based on originating ward and routing toggles.

## Do's and Don'ts

### Do:
- **Do** build all dialogs and confirmations on `Components/Modal.jsx` and `Components/ConfirmDialog.jsx` so `Esc` handling, backdrop click, focus trapping, and `z-index` layering stay consistent.
- **Do** render encounter codes (`enccode`), hospital numbers, wait durations, and currency amounts in monospace or `tabular-nums`.
- **Do** gate `animate-pulse` / `animate-ping` with `motion-reduce:animate-none` and reserve ping animation strictly for genuine high-priority alerts (never passive decorative dots).
- **Do** preserve masked privacy names (`Last - F.`) and bilingual English + Hiligaynon/Filipino instructions on `/tv-queue`.
- **Do** pair primary icons with explicit text labels or `aria-label` attributes on icon-only close/action buttons.

### Don't:
- **Don't** use native browser `alert()` or `confirm()` calls, which freeze background WebSocket/polling updates.
- **Don't** add thick left accent borders (`border-l-4` / `border-l-8`) to standalone cards; use full `1px` borders or subtle ring highlights instead.
- **Don't** hide form checkboxes with `display: none` (`hidden`); use `sr-only` with visible focus rings so keyboard users can reach every toggle.
- **Don't** surface technical jargon or `"Check console"` in UI error states; show plain-language recovery messages.
- **Don't** re-introduce stock Breeze indigo (`indigo-*`) or Laravel red (`#FF2D20`) branding into `RMPH Clearance` views.
