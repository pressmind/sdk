<?php

namespace Pressmind\Tests\Unit\CLI;

use Pressmind\CLI\AiCatalogCommand;
use Pressmind\Tests\Unit\AbstractTestCase;

class AiCatalogCommandTest extends AbstractTestCase
{
    private string $tmpRoot;
    private string $appPath;
    private string $documentRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpRoot = sys_get_temp_dir() . '/pm-ai-catalog-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->appPath = $this->tmpRoot . '/app';
        $this->documentRoot = $this->tmpRoot . '/httpdocs';
        mkdir($this->appPath, 0775, true);
        mkdir($this->documentRoot, 0775, true);

        $this->writeConfig($this->appPath . '/pm-config.php', [
            'development' => [
                'server' => [
                    'document_root' => $this->documentRoot,
                    'webserver_http' => 'https://reisen.example.com',
                ],
                'mcp' => [
                    'server_name' => 'pressmind-travel-reisen-example-com',
                    'server_title' => 'Reisen Example Travel Search',
                    'description' => 'Search and book travel products.',
                    'version' => '1.2.3',
                    'mcp_prefix' => 'travel-mcp',
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        if (isset($this->tmpRoot)) {
            $this->removeDirectory($this->tmpRoot);
        }

        parent::tearDown();
    }

    public function testHelpReturnsUsage(): void
    {
        $command = new AiCatalogCommand();

        ob_start();
        $exitCode = $command->run(['ai-catalog', '--help']);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Pressmind ARD / AI Catalog generator', $output);
        $this->assertStringContainsString('--application-path=DIR', $output);
    }

    public function testWritesCatalogAndServerCardToWellKnownDirectories(): void
    {
        $command = new AiCatalogCommand();

        ob_start();
        $exitCode = $command->run([
            'ai-catalog',
            '--application-path=' . $this->appPath,
        ]);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode, $output);

        $catalogPath = $this->documentRoot . '/.well-known/ai-catalog.json';
        $serverCardPath = $this->documentRoot . '/.well-known/mcp/server-card.json';
        $robotsPath = $this->documentRoot . '/robots.txt';
        $this->assertFileExists($catalogPath);
        $this->assertFileExists($serverCardPath);
        $this->assertFileExists($robotsPath);

        $catalog = json_decode((string) file_get_contents($catalogPath), true);
        $serverCard = json_decode((string) file_get_contents($serverCardPath), true);

        $this->assertSame('https://reisen.example.com/.well-known/mcp/server-card.json', $catalog['entries'][0]['url']);
        $this->assertSame('https://reisen.example.com/travel-mcp/sse', $serverCard['transport']['endpoint']);
        $this->assertStringNotContainsString($this->tmpRoot, (string) file_get_contents($catalogPath));
        $this->assertStringNotContainsString($this->tmpRoot, (string) file_get_contents($serverCardPath));
        $this->assertStringContainsString('Agentmap: https://reisen.example.com/.well-known/ai-catalog.json', (string) file_get_contents($robotsPath));
    }

    public function testProfileExampleProducesOnlyEnabledToolsAndAliases(): void
    {
        $config = require dirname(__DIR__, 3) . '/documentation/examples/pm-config.mcp.php';
        $config['mcp']['object_types'][101]['enabled'] = false;
        $config['mcp']['default_object_type'] = 202;
        $config['mcp']['representative_queries'] = ['Welche Orte liegen am See?', 'Welche Orte haben ein Museum?'];
        $this->writeConfig($this->appPath . '/pm-config.php', ['development' => $config]);
        ob_start();
        $exitCode = (new AiCatalogCommand())->run([
            'ai-catalog', '--application-path=' . $this->appPath, '--document-root=' . $this->documentRoot,
        ]);
        $output = ob_get_clean();
        self::assertSame(0, $exitCode, $output);
        $root = $this->documentRoot . '/.well-known/';
        $card = json_decode(file_get_contents($root . 'mcp/server-card.json'), true);
        $catalog = json_decode(file_get_contents($root . 'ai-catalog.json'), true);
        self::assertSame(['search', 'get_categories', 'fetch'], array_column($card['tools'], 'name'));
        self::assertSame(array_column($card['tools'], 'name'), $catalog['entries'][0]['capabilities']);
        self::assertSame($config['mcp']['representative_queries'], $catalog['entries'][0]['representativeQueries']);
        self::assertArrayNotHasKey('representativeQueries', $card);
        $fields = $card['tools'][0]['inputSchema']['properties'];
        self::assertSame(['place'], $fields['object_type']['enum']);
        self::assertSame(['region', 'facility'], array_keys($fields['categories']['properties']));
        self::assertArrayNotHasKey('price_max', $fields);
        self::assertStringNotContainsString('area_default', json_encode($card));
    }

    public function testWebsiteDiscoveryUsesOnlyPublicEditorialMetadata(): void
    {
        $config = require dirname(__DIR__, 3) . '/documentation/examples/pm-config.mcp.php';
        $mcp = &$config['mcp'];
        $mcp['object_types'][101]['enabled'] = false;
        $mcp['default_object_type'] = 202;
        $mcp['site_url'] = 'https://museum.example.org/';
        $mcp['server_title'] = 'Arts & Crafts';
        $mcp['description'] = 'Exhibits </script><script>alert(1)</script>';
        $mcp['mcp_prefix'] = 'services/tools';
        $mcp['representative_queries'] = ['Find galleries', 'Which museum has a café?'];
        $mcp['search']['private'] = 'do-not-publish';
        $mcp['discovery'] = array_fill_keys(['ai_catalog', 'ard', 'http_headers', 'html_links', 'json_ld', 'llms_txt', 'html_page', 'robots_agentmap'], true);
        $mcp['transport'] = ['sse' => true, 'streamable_http' => true];
        $this->writeConfig($this->appPath . '/pm-config.php', ['development' => $config]);
        $root = $this->documentRoot;
        file_put_contents($root . '/robots.txt', "User-agent: *\nDisallow: /\n");
        $args = ['ai-catalog', '--application-path=' . $this->appPath, '--document-root=' . $root];
        foreach ([true, false, false] as $dry) {
            ob_start();
            $code = (new AiCatalogCommand())->run($dry ? [...$args, '--dry-run'] : $args);
            self::assertSame(0, $code, ob_get_clean());
            if ($dry) {
                self::assertFileDoesNotExist($root . '/ai/index.html');
                self::assertFileDoesNotExist($root . '/llms.txt');
            }
        }
        self::assertFileEquals($root . '/.well-known/ai-catalog.json', $root . '/.well-known/ard.json');
        $html = file_get_contents($root . '/ai/index.html');
        $text = file_get_contents($root . '/llms.txt');
        $robots = file_get_contents($root . '/robots.txt');
        self::assertStringContainsString('Disallow: /', $robots);
        self::assertSame(1, substr_count($robots, 'Agentmap:'));
        self::assertStringContainsString('Arts &amp; Crafts', $html);
        self::assertStringNotContainsString('</script><script>', $html);
        self::assertStringContainsString('application/ld+json', $html);
        self::assertStringContainsString('rel="ard"', $html);
        foreach ([$text, $html] as $doc) {
            foreach (['do-not-publish', 'area_default', 'get_calendar', 'per_person', 'Thurgau'] as $private) {
                self::assertStringNotContainsString($private, $doc);
            }
            foreach (['POST https://museum.example.org/services/tools', 'GET https://museum.example.org/services/tools/sse', 'get_categories', 'Find galleries', 'facility'] as $value) {
                self::assertStringContainsString($value, $doc);
            }
        }
    }

    public function testExistingCustomerGuideIsNotOverwritten(): void
    {
        $config = require dirname(__DIR__, 3) . '/documentation/examples/pm-config.mcp.php';
        $this->writeConfig($this->appPath . '/pm-config.php', ['development' => $config]);
        file_put_contents($this->documentRoot . '/llms.txt', '# Editorial guide');
        ob_start();
        $code = (new AiCatalogCommand())->run([
            'ai-catalog', '--application-path=' . $this->appPath, '--document-root=' . $this->documentRoot,
        ]);
        ob_end_clean();
        self::assertSame(1, $code);
        self::assertSame('# Editorial guide', file_get_contents($this->documentRoot . '/llms.txt'));
        self::assertFileDoesNotExist($this->documentRoot . '/.well-known/ard.json');
    }

    public function testDisabledMcpDoesNotWriteDiscoveryOrRobots(): void
    {
        $this->writeConfig($this->appPath . '/pm-config.php', [
            'development' => ['mcp' => ['enabled' => false, 'site_url' => 'https://example.org']],
        ]);
        ob_start();
        $status = (new AiCatalogCommand())->run([
            'ai-catalog', '--application-path=' . $this->appPath, '--document-root=' . $this->documentRoot,
        ]);
        ob_end_clean();
        self::assertSame(1, $status);
        self::assertDirectoryDoesNotExist($this->documentRoot . '/.well-known');
        self::assertFileDoesNotExist($this->documentRoot . '/robots.txt');
    }

    public function testAppendsAgentmapToExistingRobotsTxtWithoutRemovingContent(): void
    {
        $robotsPath = $this->documentRoot . '/robots.txt';
        file_put_contents($robotsPath, "User-agent: *\nDisallow: /private/\n");

        $command = new AiCatalogCommand();

        ob_start();
        $exitCode = $command->run([
            'ai-catalog',
            '--application-path=' . $this->appPath,
        ]);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode, $output);

        $robots = (string) file_get_contents($robotsPath);
        $this->assertStringContainsString("User-agent: *\nDisallow: /private/", $robots);
        $this->assertStringContainsString('Agentmap: https://reisen.example.com/.well-known/ai-catalog.json', $robots);
    }

    public function testDoesNotDuplicateExistingAgentmapLine(): void
    {
        $robotsPath = $this->documentRoot . '/robots.txt';
        file_put_contents($robotsPath, "User-agent: *\nAgentmap: https://reisen.example.com/.well-known/ai-catalog.json\n");

        $command = new AiCatalogCommand();

        ob_start();
        $exitCode = $command->run([
            'ai-catalog',
            '--application-path=' . $this->appPath,
        ]);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode, $output);

        $robots = (string) file_get_contents($robotsPath);
        preg_match_all('/^Agentmap:/m', $robots, $matches);
        $this->assertCount(1, $matches[0]);
    }

    public function testDryRunDoesNotWriteFiles(): void
    {
        $command = new AiCatalogCommand();

        ob_start();
        $exitCode = $command->run([
            'ai-catalog',
            '--application-path=' . $this->appPath,
            '--dry-run',
        ]);
        $output = ob_get_clean();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Dry run', $output);
        $this->assertFileDoesNotExist($this->documentRoot . '/.well-known/ai-catalog.json');
        $this->assertFileDoesNotExist($this->documentRoot . '/.well-known/mcp/server-card.json');
        $this->assertFileDoesNotExist($this->documentRoot . '/robots.txt');
    }

    public function testInvalidApplicationPathReturnsError(): void
    {
        $command = new AiCatalogCommand();

        ob_start();
        $exitCode = $command->run([
            'ai-catalog',
            '--application-path=' . $this->tmpRoot . '/missing',
        ]);
        $output = ob_get_clean();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Application path is not a directory', $output);
    }

    public function testMissingDocumentRootReturnsError(): void
    {
        $command = new AiCatalogCommand();

        ob_start();
        $exitCode = $command->run([
            'ai-catalog',
            '--application-path=' . $this->appPath,
            '--document-root=' . $this->tmpRoot . '/missing-httpdocs',
        ]);
        $output = ob_get_clean();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Document root is not a directory', $output);
    }

    private function writeConfig(string $path, array $config): void
    {
        file_put_contents($path, "<?php\n\$config = " . var_export($config, true) . ';');
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
