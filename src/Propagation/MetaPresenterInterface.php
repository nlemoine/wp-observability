<?php

declare(strict_types=1);

namespace n5s\WpObservability\Propagation;

/**
 * One meta tag of the page head, which MetaEmitter prints with the others. After Yoast SEO's presenters, whose
 * __toString() renders one tag: here the tag, escaped and without a line break, or '' when there is nothing to print.
 */
interface MetaPresenterInterface extends \Stringable
{
}
