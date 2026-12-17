<?php

declare(strict_types=1);

namespace Pressmind\Tests\Unit\CLI;

use PHPUnit\Framework\TestCase;

final class McpSetupCommandTest extends TestCase
{
    private string $dir;
    private array $config;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pm-setup-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->config = [
            'server' => ['webserver_http' => 'https://catalog.example.org'],
            'database' => ['password' => 'PRIVATE_TEST_MARKER'],
            'data' => [
                'media_types' => [101 => 'Offer', 202 => 'Place', 303 => 'Unindexed'],
                'search_mongodb' => ['enabled' => true, 'search' => [
                    'build_for' => [101 => [['language' => 'en', 'origin' => 0]], 202 => [['language' => 'en', 'origin' => 0]]],
                    'categories' => [101 => ['region_default' => null, 'topic_default' => null],
                        202 => ['area_default' => null, 'facilities_default' => ['from' => 'other']]],
                ]],
            ],
        ];
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private function cli(string $args, int $status = 0): string
    {
        $config = '<?php $config = ' . var_export(['development' => $this->config], true) . ';';
        file_put_contents($this->dir . '/pm-config.php', $config);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/bin/mcp-setup')
            . ' --env=development --pm-config=pm-config.php --application-path=' . escapeshellarg($this->dir)
            . ' ' . $args . ' 2>&1';
        exec($command, $lines, $code);
        $text = implode("\n", $lines);
        self::assertSame($status, $code, $text);
        self::assertStringNotContainsString('PRIVATE_TEST_MARKER', $text);
        self::assertSame($config, file_get_contents($this->dir . '/pm-config.php'));
        return $text;
    }

    public function testDraftIsPrivateAndInert(): void
    {
        $log = $this->cli('--check', 1);
        self::assertStringContainsString('region_default', $log);
        self::assertStringContainsString('303', $log);
        self::assertSame(['pm-config.php'], array_values(array_diff(scandir($this->dir), ['.', '..'])));
        $this->cli('--install --output=' . escapeshellarg($this->dir . '/draft'));
        $file = $this->dir . '/draft/pm-config.mcp.php';
        $draft = (require $file)['mcp'];
        self::assertFalse($draft['enabled']);
        self::assertSame([101, 202], array_keys($draft['object_types']));
        self::assertSame('en', $draft['search']['language_code']);
        self::assertFalse($draft['object_types'][101]['enabled']);
        self::assertSame([], $draft['object_types'][101]['fields']);
        self::assertContains('facilities_default', $draft['object_types'][202]['categories']);
        self::assertStringNotContainsString('PRIVATE_TEST_MARKER', file_get_contents($file));
        self::assertDirectoryDoesNotExist($this->dir . '/draft/public');
    }

    public function testBundleIsRepeatableAndNeverOverwritesEdits(): void
    {
        $this->config += require dirname(__DIR__, 3) . '/documentation/examples/pm-config.mcp.php';
        $this->config['mcp']['mcp_prefix'] = 'api/catalog';
        $out = $this->dir . '/release';
        $args = '--install --output=' . escapeshellarg($out) . ' --port=18742';
        $this->cli($args);
        $this->cli($args);
        $routes = file_get_contents($out . '/nginx.conf');
        self::assertStringContainsString('location = /api/catalog/message', $routes);
        self::assertStringContainsString('127.0.0.1:18742', $routes);
        self::assertStringContainsString('rel="ai-catalog"', file_get_contents($out . '/head.html'));
        self::assertFileExists($out . '/robots.append.txt');
        self::assertFileDoesNotExist($out . '/public/robots.txt');
        $file = $out . '/public/.well-known/ai-catalog.json';
        self::assertStringNotContainsString('PRIVATE_TEST_MARKER', file_get_contents($file));
        file_put_contents($file, 'manual edit');
        $this->cli($args, 1);
        self::assertSame('manual edit', file_get_contents($file));
    }

    public function testInvalidInputCannotPublish(): void
    {
        $arg = '--install --output=' . escapeshellarg($this->dir . '/bad');
        $this->cli($arg . ' --test', 1);
        $this->cli($arg . ' --env=typo', 1);
        $this->config['mcp'] = ['search' => []];
        $this->cli($arg, 1);
        $this->config['mcp'] = ['enabled' => true, 'object_types' => []];
        $this->cli($arg, 1);
        self::assertDirectoryDoesNotExist($this->dir . '/bad');
    }

    public function testProfileChecksRejectWrongIndexOrMissingAudience(): void
    {
        $this->config += require dirname(__DIR__, 3) . '/documentation/examples/pm-config.mcp.php';
        $args = '--install --output=' . escapeshellarg($this->dir . '/release');
        $this->config['data']['search_mongodb']['search']['groups'] = [['101' => ['field' => 'brand']]];
        unset($this->config['mcp']['search']['group_keys']);
        self::assertStringContainsString('group_keys', $this->cli($args, 1));
        $this->config['mcp']['search']['group_keys'] = ['public'];
        $this->config['mcp']['search']['language_code'] = 'fr';
        self::assertStringContainsString('language_code', $this->cli($args, 1));
        $this->config['mcp']['search']['language_code'] = 'en';
        $this->config['mcp']['object_types'][101]['categories']['region'] = 'typo';
        self::assertStringContainsString('category mapping', $this->cli($args, 1));
        self::assertDirectoryDoesNotExist($this->dir . '/release');
    }

    public function testOnlySelectedFeaturesArePublished(): void
    {
        $this->config += require dirname(__DIR__, 3) . '/documentation/examples/pm-config.mcp.php';
        $mcp = &$this->config['mcp'];
        $mcp['object_types'][101]['enabled'] = false;
        $mcp['default_object_type'] = 202;
        $mcp['transport']['sse'] = false;
        $mcp['discovery'] = ['robots_agentmap' => false];
        unset($mcp['representative_queries']);
        $out = $this->dir . '/editorial';
        $this->cli('--install --output=' . escapeshellarg($out));
        self::assertFileDoesNotExist($out . '/head.html');
        self::assertFileDoesNotExist($out . '/robots.append.txt');
        self::assertFileDoesNotExist($out . '/public/llms.txt');
        self::assertStringNotContainsString('/sse', file_get_contents($out . '/nginx.conf'));
        $card = json_decode(file_get_contents($out . '/public/.well-known/mcp/server-card.json'), true);
        self::assertSame(['place'], $card['tools'][0]['inputSchema']['properties']['object_type']['enum']);
        self::assertNotContains('get_calendar', array_column($card['tools'], 'name'));
        self::assertStringContainsString('disabled type', $this->cli('--test --sample=offer:123', 1));
    }

    public function testExistingContentAndSymlinksArePreserved(): void
    {
        $args = '--install --output=' . escapeshellarg($this->dir . '/other');
        mkdir($this->dir . '/existing');
        symlink($this->dir . '/existing', $this->dir . '/other');
        $this->cli($args, 1);
        self::assertFileDoesNotExist($this->dir . '/existing/pm-config.mcp.php');
        unlink($this->dir . '/other');
        mkdir($this->dir . '/other');
        file_put_contents($this->dir . '/other/llms.txt', 'website');
        $this->cli($args, 1);
        self::assertSame('website', file_get_contents($this->dir . '/other/llms.txt'));
    }
}
