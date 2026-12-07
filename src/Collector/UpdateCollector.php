<?php

declare(strict_types=1);

namespace n5s\WpObservability\Collector;

use n5s\WpObservability\Component\ComponentType;
use n5s\WpObservability\Hook\HooksInterface;
use n5s\WpObservability\Logs\Channel;
use n5s\WpObservability\Logs\ChannelLogger;
use n5s\WpObservability\Logs\Severity;
use n5s\WpObservability\Trace\Attributes;
use n5s\WpObservability\Trace\ErrorType;
use n5s\WpObservability\Trace\ExceptionMessageSanitizer;
use n5s\WpObservability\Trace\Tracer;

/**
 * Automatic updates: WP_Automatic_Updater fires automatic_updates_complete once, with its results keyed by type (core,
 * plugin, theme, translation), each an object whose result is the upgrader's. A failure of the update channel, at the
 * Error severity, is what the upgraders themselves test (Plugin_Upgrader::upgrade(): ! $this->result ||
 * is_wp_error( $this->result )): a WP_Error, with its first code and message; or an empty result, null or false, with
 * error.type _OTHER and no message. A plugin, theme or translation whose download, unpacking or filesystem step failed
 * leaves null there, its reason only in the skin's messages, which also hold the download URL and any output echoed
 * during the update: never read. Anything else is a success: true for a plugin or a theme, the new version for core,
 * the array install_package() built for a translation. Built only when the channel is on. Read first on the action:
 * the type, the slug of the item and the error's first code and message, never the error's data (paths, a download
 * URL). The component is the one whose update failed: a plugin by its slug, a theme by its directory, core without a
 * name, a translation as the plugin, theme or core it belongs to. Installs and updates run by hand do not go through
 * this action, and are not recorded.
 */
final readonly class UpdateCollector implements CollectorInterface
{
    public function __construct(
        private HooksInterface $hooks,
        private ChannelLogger $logger,
        private ExceptionMessageSanitizer $sanitizer,
    ) {
    }

    public function register(Tracer $tracer): void
    {
        $this->hooks->addAction('automatic_updates_complete', function (mixed $results = null): void {
            $this->log($results);
        }, \PHP_INT_MIN, 1);
    }

    private function log(mixed $results): void
    {
        if (!\is_array($results)) {
            return;
        }
        foreach ($results as $type => $updates) {
            if (!\is_string($type) || !\is_array($updates)) {
                continue;
            }
            foreach ($updates as $update) {
                $this->logUpdate($type, $update);
            }
        }
    }

    /** One result: a WP_Error or an empty one (null, false) is a failure; anything else, or no result at all, is none. */
    private function logUpdate(string $type, mixed $update): void
    {
        if (!\is_object($update) || !\property_exists($update, 'result')) {
            return;
        }
        $result = $update->result;
        if ($result instanceof \WP_Error || !(bool) $result) {
            $this->logFailure($type, $update->item ?? null, $result instanceof \WP_Error ? $result : null);
        }
    }

    private function logFailure(string $type, mixed $item, ?\WP_Error $error): void
    {
        $errorType = $error instanceof \WP_Error ? ErrorType::fromCode($error->get_error_code()) : ErrorType::OTHER;
        // A message that is no string is none.
        $message = $error?->get_error_message();
        $message = \is_string($message) ? $this->sanitizer->sanitize($message) : '';
        [$componentType, $name] = $this->component($type, $item);
        $attributes = ['error.type' => $errorType];
        if ($componentType instanceof ComponentType) {
            $attributes['wp.component.type'] = $componentType->value;
        }
        if ($name !== null) {
            $attributes['wp.component.name'] = $name;
        }
        $body = $message === '' ? $errorType : $errorType . ': ' . $message;
        $this->logger->log(Channel::Update, Severity::Error, $body, Attributes::create($attributes), $type . "\0" . ($name ?? '') . "\0" . $errorType);
    }

    /**
     * The component an item updates: a plugin's slug, a theme's directory, core without a name; a translation names the
     * plugin, theme or core it belongs to by its own type and slug (Language_Pack_Upgrader::get_name_for_update()). A
     * name that is no non-empty string is left out.
     *
     * @return array{?ComponentType, ?string}
     */
    private function component(string $type, mixed $item): array
    {
        // Where the name is: a theme offer names its directory "theme", every other offer "slug".
        $property = $type === 'theme' ? 'theme' : 'slug';
        if ($type === 'translation') {
            $type = \is_object($item) ? ($item->type ?? null) : null;
        }
        $componentType = match ($type) {
            'plugin' => ComponentType::Plugin,
            'theme' => ComponentType::Theme,
            'core' => ComponentType::Core,
            default => null,
        };
        $name = \is_object($item) && ($componentType === ComponentType::Plugin || $componentType === ComponentType::Theme) ? ($item->{$property} ?? null) : null;

        return [$componentType, \is_string($name) && $name !== '' ? $name : null];
    }
}
