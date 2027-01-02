<?php

namespace Tests\Fixtures;

use League\Flysystem\Adapter\Local;
use League\Flysystem\Config;

/**
 * Local adapter which stores fewer bytes than it is given, the way a remote
 * storage provider can fail part way through a write.
 */
class TruncatingLocalAdapter extends Local
{
    public function write($path, $contents, Config $config)
    {
        return parent::write($path, substr($contents, 0, 1), $config);
    }

    public function writeStream($path, $resource, Config $config)
    {
        return parent::write($path, fread($resource, 1), $config);
    }

    public function update($path, $contents, Config $config)
    {
        return $this->write($path, $contents, $config);
    }

    public function updateStream($path, $resource, Config $config)
    {
        return $this->writeStream($path, $resource, $config);
    }
}
