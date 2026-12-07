<?php
namespace Tests\Unit;

use Illuminate\Log\Writer;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

/**
 * A log file that can't be opened must not break the request:
 * records go to PHP error_log() and the file is used again once it's writable.
 */
class LogWriteFallbackTest extends TestCase
{
    protected $tmp_dir;
    protected $error_log;
    protected $orig_error_log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp_dir = sys_get_temp_dir().'/fs-log-test-'.uniqid();
        mkdir($this->tmp_dir);

        // Catch error_log() output in a file.
        $this->error_log = $this->tmp_dir.'/php-error.log';
        $this->orig_error_log = ini_set('error_log', $this->error_log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->orig_error_log);

        chmod($this->tmp_dir, 0755);
        foreach (glob($this->tmp_dir.'/*') as $file) {
            chmod($file, 0644);
            unlink($file);
        }
        rmdir($this->tmp_dir);

        parent::tearDown();
    }

    public function testSingleFileFallsBackToErrorLog()
    {
        $file = $this->tmp_dir.'/laravel.log';
        touch($file);
        chmod($file, 0444);
        $this->skipIfStillWritable($file);

        $writer = new Writer(new Logger('testing'));
        $writer->useFiles($file);

        $writer->error('first error');
        $writer->error('second error');

        $this->assertSame('', file_get_contents($file));
        $error_log = file_get_contents($this->error_log);
        $this->assertStringContainsString('could not be opened', $error_log);
        $this->assertSame(1, substr_count($error_log, 'could not be opened'));
        $this->assertStringContainsString('testing.ERROR: first error', $error_log);
        $this->assertStringContainsString('testing.ERROR: second error', $error_log);

        // Permissions fixed: the next record goes to the file again.
        chmod($file, 0644);
        $writer->error('third error');

        $this->assertStringContainsString('testing.ERROR: third error', file_get_contents($file));
        $this->assertStringNotContainsString('third error', file_get_contents($this->error_log));
    }

    public function testDailyFileFallsBackToErrorLog()
    {
        $writer = new Writer(new Logger('testing'));
        $writer->useDailyFiles($this->tmp_dir.'/laravel.log', 5);

        // Directory is read-only, so the daily file can't be created.
        chmod($this->tmp_dir, 0555);
        $this->skipIfStillWritable($this->tmp_dir);
        // error_log() can't write into the read-only dir either.
        ini_set('error_log', $this->error_log = sys_get_temp_dir().'/fs-log-test-'.uniqid().'.log');

        try {
            $writer->error('daily error');
        } finally {
            chmod($this->tmp_dir, 0755);
        }

        $error_log = file_get_contents($this->error_log);
        unlink($this->error_log);

        $this->assertStringContainsString('could not be opened', $error_log);
        $this->assertStringContainsString('testing.ERROR: daily error', $error_log);
    }

    protected function skipIfStillWritable($path)
    {
        clearstatcache();
        if (is_writable($path)) {
            $this->markTestSkipped('File permissions are not enforced (running as root?).');
        }
    }
}
