<?php

namespace Illuminate\Log;

use Monolog\Handler\RotatingFileHandler;

class SafeRotatingFileHandler extends RotatingFileHandler
{
    use FallbackToErrorLog;
}
