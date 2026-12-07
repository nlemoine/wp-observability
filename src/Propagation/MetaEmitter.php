<?php

declare(strict_types=1);

namespace n5s\WpObservability\Propagation;

use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Request\RequestContext;
use n5s\WpObservability\Trace\Tracer;

/**
 * Prints the meta tags of its presenters in the page head, for the browser SDKs that read the document. After
 * wp-sentry's render_trace_propagation_meta(): on wp_print_scripts and admin_print_scripts, before the head scripts
 * are printed, on the front, the login screen and admin screens. One emitter for every presenter, as Yoast SEO's
 * front-end integration prints its presenters. No collector: it records no span, so Bootstrap registers it itself,
 * never through Collectors, as ServerTimingEmitter.
 */
final class MetaEmitter
{
    /** @var \Closure(string): void */
    private readonly \Closure $echo;

    /** Whether a tag was printed, on either hook. */
    private bool $printed = false;

    /** Whether admin_print_scripts printed one: only an admin head fires it. */
    private bool $printedInAdminHead = false;

    /**
     * @param list<MetaPresenterInterface> $presenters printed in this order
     * @param ?callable(string): void $echo defaults to echo; injectable for tests
     */
    public function __construct(
        private readonly HooksInterface $hooks,
        private readonly array $presenters,
        ?callable $echo = null,
    ) {

        $this->echo = $echo === null
            ? static function (string $html): void {
                echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each presenter escapes its own tag.
            }
            : $echo(...);
    }

    /**
     * First on both hooks: a plugin may print a script from a callback on the same hook. Two latches, one print per
     * head:
     * - wp_print_scripts prints only while nothing has been printed. It fires on every wp_print_scripts() call (a
     *   plugin's in the body included), and in an admin head after admin_print_scripts (print_head_scripts()).
     * - admin_print_scripts prints once, even after wp_print_scripts printed: on the block editor, the site editor and
     *   the block widgets screens (and the Customizer with block widgets), _wp_get_iframed_editor_assets() fires
     *   wp_print_scripts inside ob_start(), for the editor iframe's assets, before admin-header.php prints the head.
     * Nothing registered in a context that has no page: WP-CLI, cron, XML-RPC and admin-ajax, whose parse-embed and
     * parse-media-shortcode actions print scripts into their JSON. Constants decide those contexts, so the root's
     * context at registration is final (RequestContext::correct() never overwrites them).
     */
    public function register(Tracer $tracer): void
    {
        $context = RequestContext::fromSpan($tracer->getRootSpan());
        if (\in_array($context, [RequestContext::WpCli, RequestContext::Cron, RequestContext::XmlRpc, RequestContext::Ajax], true)) {
            return;
        }
        $this->hooks->addAction('wp_print_scripts', function () use ($tracer): void {
            if (!$this->printed) {
                $this->render($tracer);
            }
        }, \PHP_INT_MIN, 0);
        $this->hooks->addAction('admin_print_scripts', function () use ($tracer): void {
            if (!$this->printedInAdminHead) {
                $this->printedInAdminHead = $this->render($tracer);
            }
        }, \PHP_INT_MIN, 0);
    }

    /**
     * Every presenter's tag, in one print; whether something was printed. A firing where every presenter gives '' leaves
     * the latches as they were. Nothing once the tracer has ended, nor in a REST request: the route
     * /wp-block-editor/v1/settings runs _wp_get_iframed_editor_assets() into its JSON. The context is read now, not at
     * registration: WordPress corrects a URL wrongly guessed as REST.
     */
    private function render(Tracer $tracer): bool
    {
        if ($tracer->hasEnded() || RequestContext::fromSpan($tracer->getRootSpan()) === RequestContext::Rest) {
            return false;
        }
        $html = '';
        foreach ($this->presenters as $presenter) {
            $tag = (string) $presenter;
            if ($tag !== '') {
                $html .= $tag . "\n";
            }
        }
        if ($html === '') {
            return false;
        }
        $this->printed = true;
        ($this->echo)($html);

        return true;
    }
}
