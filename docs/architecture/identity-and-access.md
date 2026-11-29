# Identity and access

The Identity module implements the IAM diagrams referenced by issue #2. `users` retain the permanent identity used by business transactions. Deactivation prevents authentication and revokes sessions; users are not deleted.

## Authorization model

Permissions use stable `module.action` codes. System roles receive permissions through `role_permissions`, and staff receive roles through `role_assignments`. The baseline roles are Administrator, Store Manager, Cashier, Auditor and Protected Data Exporter.

Authorization is deny-first and runs on the server. Protected requests require an active user, a non-revoked tracked session, the action permission and, when applicable, an assigned location or register. Controllers and posting services repeat scope checks for resource identifiers supplied by clients.

The Administrator role is global. Other roles are constrained by `location_staff` and `register_staff`. Register scope requires the corresponding location assignment. The Auditor role is read-only; protected exports require the separate exporter role.

## Authentication and sessions

Laravel hashes passwords and reset tokens. Password reset requests return the same response for existing and unknown addresses. Admin-created staff receive a reset/setup link rather than an administrator-visible password.

`auth_sessions` tracks expiry, last activity and revocation independently from Laravel's session storage. Logout, password reset and account deactivation revoke tracked sessions. Raw framework session identifiers are not stored in identity audit records or displayed to administrators.

## Exception approvals

Approvals record requester, approver, protected permission, reason, amount, location/register context and decision time. Self-approval is rejected. Approved exceptions expire after 30 minutes and must match the exact action and context. Consumption occurs inside the protected business transaction and does not grant another permission or role.

## Audit evidence

`identity_audit_events` records user creation, status changes, role changes, authentication, password reset, session revocation and approval decisions. Details contain identifiers and safe field names, not credentials, tokens, raw sessions or request bodies.
