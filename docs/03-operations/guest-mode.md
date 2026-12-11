# Guest access

The React application is served from `/` and its client-side pages. The
`ui_security.login_required` setting controls whether owner-only application
features require an owner session. It defaults to `true`.

Guest access to the API is controlled by each route's authentication and
response policy. Public health, liveness, OpenAPI, and redacted status
responses remain available according to the route regression test. Catalog,
media worker, administration, and other protected API routes retain their
configured API key or owner-session requirements.

Changing the owner login setting does not remove API key requirements from
protected API routes. Review the route definitions and API authentication
middleware when changing access policy.
