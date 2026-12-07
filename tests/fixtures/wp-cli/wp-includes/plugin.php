<?php

// wp-hook-kit loads the hook API from ABSPATH before WordPress does: the test WordPress install's own file.
require \dirname(__DIR__, 4) . '/tmp/wordpress/wp-includes/plugin.php';
