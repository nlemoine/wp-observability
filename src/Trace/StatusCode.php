<?php

declare(strict_types=1);

namespace n5s\WpObservability\Trace;

/** OTLP status codes, values are the protobuf integers. */
enum StatusCode: int
{
    case Unset = 0;
    case Ok = 1;
    case Error = 2;
}
