# Architecture overview

SanCore POS uses a Laravel modular monolith. Laravel serves Blade pages and web routes from one deployment. React and TypeScript provide interactive components inside those pages. Vite compiles the entry points and Tailwind supplies the shared theme and utilities.

- `app/Domain/<Module>` owns business rules and workflows. Add Actions, Services, Models, DTOs, Contracts, Events, Exceptions or ValueObjects when a module needs them.
- `app/Shared` holds genuinely cross-domain Contracts, DTOs, Enums, Exceptions, Services and ValueObjects. Dependencies flow from domains toward Shared.
- `app/Http` holds controllers, Form Requests and HTTP middleware. Controllers authorize, validate, invoke a domain action and return the response.
- `app/Models` holds framework-wide Eloquent models such as User. Module-owned persistence belongs in its domain. `app/Policies` handles resource authorization.
- `app/Providers` configures the application. `app/Events`, `app/Listeners` and `app/Jobs` hold cross-cutting infrastructure when needed.
- `resources/views/layouts` holds reusable Blade layouts. `resources/js/app.tsx` mounts React into Blade-provided elements. Reusable React components live in `resources/js/components`, and module-specific components can be grouped by module under `resources/js`. Shared CSS lives in `resources/css/app.css`.

Use Laravel sessions and the web middleware stack for management pages and same-origin interactive requests. Eloquent and transactions implement persistence. Post-commit events or jobs may notify downstream consumers after a write succeeds.
