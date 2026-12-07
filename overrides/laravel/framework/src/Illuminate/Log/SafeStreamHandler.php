<?php

namespace Illuminate\Log;

use Monolog\Handler\StreamHandler;

class SafeStreamHandler extends StreamHandler
{
    use FallbackToErrorLog;
}
