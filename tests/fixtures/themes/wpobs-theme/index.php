<?php

declare(strict_types=1);

// Not get_header() nor get_footer(): Mantle's testkit hooks them and loads their file a second time.
get_template_part('template-parts/header');
while (have_posts()) {
    the_post();
    get_template_part('template-parts/content');
}
get_template_part('template-parts/footer');
