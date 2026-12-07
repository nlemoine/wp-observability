<?php

// WP-CLI's load_wordpress() requires this file once wp-config.php is evaluated (the wpobs-late command calls it from
// its callback, as `wp eval` does). The test commands need no WordPress: only the hook API loads here, which
// load_wordpress() calls next. A booted package has loaded it already through wp-hook-kit; a disabled one has not.
require_once ABSPATH . 'wp-includes/plugin.php';
