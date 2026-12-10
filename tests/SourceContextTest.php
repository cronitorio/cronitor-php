<?php

namespace Cronitor\Tests;

use Cronitor\Client;
use Cronitor\Transport;

/**
 * Source lines are read only from files of the project. The file name of a frame comes from the
 * throwable, and code can build a throwable with any file name.
 */
final class SourceContextTest extends TestBase
{
    private $events = [];
    private $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/cronitor-source-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/app', 0700, true);
        mkdir($this->directory . '/other', 0700, true);
        file_put_contents($this->directory . '/app/small.php', "<?php\n// line two of the project file\n");
        file_put_contents($this->directory . '/other/outside.php', "<?php\n// line two of the outside file\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory . '/app');
        rmdir($this->directory . '/other');
        rmdir($this->directory);
        parent::tearDown();
    }

    private function topFrame($file, $line, array $options = [])
    {
        $client = new Client(null, $options + ['ingestKey' => 'ing_abc123', 'projectRoot' => $this->directory . '/app']);
        $client->setTransport(new Transport(function ($url, $body) {
            $this->events[] = json_decode(explode("\n", gzdecode($body))[2], true);
            return ['code' => 200, 'headers' => [], 'error' => null];
        }));
        $this->assertIsString($client->captureException(new \ErrorException('probe', 0, E_WARNING, $file, $line)));
        $frames = end($this->events)['exception']['values'][0]['stacktrace']['frames'];
        $top = end($frames);
        $this->assertSame($file, $top['abs_path']);
        return $top;
    }

    private function assertNoSource(array $frame)
    {
        $this->assertNull($frame['context_line']);
        $this->assertSame([], $frame['pre_context']);
        $this->assertSame([], $frame['post_context']);
    }

    public function testAFileOfTheProjectIsRead()
    {
        $frame = $this->topFrame($this->directory . '/app/small.php', 2);

        $this->assertSame('// line two of the project file', $frame['context_line']);
        $this->assertSame(['<?php'], $frame['pre_context']);
    }

    public function testAFileOutsideTheProjectIsNotRead()
    {
        $this->assertNoSource($this->topFrame($this->directory . '/other/outside.php', 2));
        $this->assertNoSource($this->topFrame($this->directory . '/app/../other/outside.php', 2));
        $this->assertNoSource($this->topFrame('/proc/self/environ', 1));
        $this->assertNoSource($this->topFrame('/etc/hostname', 1));
    }

    public function testALinkToAFileOutsideTheProjectIsNotRead()
    {
        symlink($this->directory . '/other/outside.php', $this->directory . '/app/link.php');

        $this->assertNoSource($this->topFrame($this->directory . '/app/link.php', 2));
    }

    public function testAVeryLargeFileIsNotRead()
    {
        $large = $this->directory . '/app/large.php';
        file_put_contents($large, "<?php\n" . str_repeat(str_repeat('x', 1023) . "\n", 3 * 1024));

        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        $frame = $this->topFrame($large, 2);

        $this->assertNoSource($frame);
        $this->assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testWithoutAProjectRootOnlyRegularFilesWithContentAreRead()
    {
        $options = ['projectRoot' => null];

        $this->assertNoSource($this->topFrame('/proc/self/environ', 1, $options));
        $this->assertNoSource($this->topFrame('php://memory', 1, $options));
        $this->assertNoSource($this->topFrame('file://' . $this->directory . '/app/small.php', 2, $options));
        $this->assertNoSource($this->topFrame($this->directory . '/app', 1, $options));
        $frame = $this->topFrame($this->directory . '/other/outside.php', 2, $options);
        $this->assertSame('// line two of the outside file', $frame['context_line']);
    }
}
