# ADR-0008: Inertia instead of a separate SPA

- Status: accepted (owner approved phase 0 on 2026-12-24)
- Date: 2026-12-24

## Context
Interactive pages (code editor, live test scale, live scoreboard) and ordinary pages (catalogue, admin, forms).
A public REST API `/api/v1` is required anyway, for tokens and integrations.

## Options
1. **Separate SPA** (React + router + client state) consuming `/api/v1`. Clean separation; doubles the work: every
   screen needs an API endpoint, client-side auth, client-side routing, and access rules are checked twice.
2. **Blade + Alpine/Livewire.** Least JavaScript; a CodeMirror 6 editor and the animated test scale fight the
   server-driven re-render model.
3. **Inertia with React and TypeScript.** Server routes, controllers and policies; React components receive typed
   props. No client router, no SPA auth.

## Decision
Inertia (Laravel adapter v3, React 19, TypeScript strict). `/api/v1` is designed separately for external clients and
is not used by the pages, so the API can stay small and versioned. Props types are generated from PHP DTOs so
the server and the components cannot drift silently.

## Price
- Pages are coupled to the Laravel backend; a mobile app (out of scope) would use `/api/v1`, not page props.
- Two read paths (page props and API) must apply the same policies; both call the same module contracts, and the
  access tests cover both.
- SSR for first paint is optional and adds a Node process; decided in phase 9 based on measured LCP.

## Revisit when
A second client (mobile, external frontend) needs most of the screens, at which point the API becomes the product
and a SPA consuming it costs little extra.
