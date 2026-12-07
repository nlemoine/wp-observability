<?php

declare(strict_types=1);

namespace n5s\WpObservability\Component;

/** Query Monitor's component types (QM_Component::TYPE_*), the ones a vanilla or Composer install has. */
enum ComponentType: string
{
    case Plugin = 'plugin';
    case MuPlugin = 'mu-plugin';
    case Theme = 'theme';
    case Dropin = 'dropin';
    case Core = 'core';
}
