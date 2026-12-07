# Server-Timing

`withServerTiming()` adds a `Server-Timing` response header with the phases that have finished when it leaves.

- It is sent to administrators only by default (`manage_options`). Pass a gate, a closure, to change that (not a function name: WordPress has not defined its capability functions when `wp-config.php` runs):

  ```php
  ->withServerTiming(static fn (): bool => current_user_can('edit_posts'))
  ```

- A full-page cache that ignores cookies could store an administrator's response with its header. The package sets no cache header.
- It is sent once per request, before output starts, at one point per context:
  - template requests: at `template_redirect`, with the trunk phases and `wp.main`;
  - served REST requests: at the start of `rest_pre_serve_request`, with the trunk phases, `wp.main`, `wp.rest.init` and the finished `wp.rest.dispatch` spans;
  - admin screens, ajax and `admin-post.php`: at the end of `admin_init`, with the trunk phases, `wp.admin.menu` on a screen and `wp.admin.init`.
- The phases still running at that point (`wp.template`, `wp.rest`, `wp.ajax`, `wp.admin.screen`, `wp.admin-post`, `wp.shutdown`), sub-phases and detail spans are not in it. Cron, login, XML-RPC and WP-CLI get no header.
- With the default gate, opening a `/wp-json/...` URL directly in the browser gives no header: without a nonce, WordPress treats a cookie-authenticated REST request as anonymous. Requests made with `apiFetch` send `X-WP-Nonce` and get it.
- Durations are in milliseconds with two decimals. The value stays under 2000 bytes; entries past the limit are dropped.
- The `traceparent` field a RUM SDK reads is separate: sent to every visitor and turned on by `OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS` ([Browser trace context](browser.md#the-header)). Both can be on, each with its own `Server-Timing` field.
