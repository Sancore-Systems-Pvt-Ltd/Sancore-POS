# Security and logging

Keep .env and .env.testing local. Generate separate application keys and give each environment its own database account. In production inject secrets through the deployment environment, serve from public/, use HTTPS, set APP_ENV=production, APP_DEBUG=false and SESSION_SECURE_COOKIE=true, and restrict access to logs.

Authorize requests in Laravel with middleware and policies regardless of component visibility. Validate business inputs using Form Requests. Blade forms use @csrf. Same-origin Axios requests use Laravel's XSRF cookie and send Accept: application/json. The Blade layout also exposes a CSRF meta token for other same-origin clients.

Form Request failures use Laravel's default Blade redirects and validation error bag or a JSON 422 response. Throw BusinessRuleException for expected state conflicts. Pass a fixed, user-facing message with no confidential context. Clients receive HTTP 409 with the business_rule_violation code or an escaped Blade error page. Unexpected exceptions use Laravel's generic responses with debug off. Database errors record the exception type and SQLSTATE to keep SQL bindings and connection details out of the log.

The daily log writes under storage/logs. LOG_LEVEL controls severity and LOG_DAILY_DAYS controls retention. Use debug locally when needed and warning or an explicitly configured level in production. Log structured operation names, record IDs and correlation IDs where useful. Keep request bodies, headers, credentials, session identifiers, access tokens and sensitive payment data out of logs and exception messages. Use parameterized queries and disable PHP exception trace arguments in production (zend.exception_ignore_args=On).
