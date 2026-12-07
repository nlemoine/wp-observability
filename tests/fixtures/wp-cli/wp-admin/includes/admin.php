<?php

// WP-CLI's load_wordpress() requires this file after wp-settings.php (the wpobs-late command calls it from its
// callback, as `wp eval` does). The test commands need no admin API: nothing loads here.
