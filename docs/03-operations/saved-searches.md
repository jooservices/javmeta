# Owner saved searches

The movie and performer UI stores named filters in the owner-scoped `user_marks`
table. The React UI uses the owner API in `/api/v2/me/saved-searches`:

- `GET` lists the signed-in owner's searches.
- `POST` creates one with `name`, `query`, and optional `target` (`movie` or
  `performer`).
- `PATCH /{id}` updates its name or query.
- `DELETE /{id}` removes it.

Unsafe requests use the web session and CSRF token. API keys do not replace the
owner session for this feature. Names are trimmed, search queries are bounded,
and duplicate names for the same target replace the owner's previous entry.
Owner data remains separate from browser-local filters.

The API contract and behavior are covered by the API v2 saved-search tests.
