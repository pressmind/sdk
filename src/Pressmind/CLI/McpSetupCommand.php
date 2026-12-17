<?php

declare(strict_types=1);

namespace Pressmind\CLI;

use InvalidArgumentException;
use Pressmind\Config;
use Pressmind\MCP\Setup\Bundle;
use Pressmind\MCP\Setup\Configuration;
use Pressmind\MCP\Setup\Probe;
use RuntimeException;

final class McpSetupCommand extends AbstractCommand
{
    protected function execute(): int
    {
        if ($this->hasOption('help') || $this->hasOption('h')) {
            $this->output->writeln(<<<'HELP'
Usage: mcp-setup --check | --install --output=DIR [--port=8080] | --test [--sample=alias:id,...]
  --application-path=DIR    Directory containing pm-config.php (default MCP_APPLICATION_PATH or cwd)
  --pm-config=FILE          Basename (default PM_CONFIG or pm-config.php)
  --env=ENV                 development, testing or production (default APP_ENV or development)
  --check                   Inspect index, profiles and local service prerequisites offline
  --install                 Stage a disabled draft or an enabled profile bundle in a new private DIR
  --test                    Read public discovery and call all configured profile tools
No edits to pm-config.php, webroot or system services. See documentation/mcp-setup.md.
HELP);
            return 0;
        }
        try {
            $modes = array_intersect(['check', 'install', 'test'], array_keys($this->options));
            $mode = reset($modes);
            $extra = match ($mode) {
                'install' => ['output', 'port'],
                'test' => ['sample'],
                default => [],
            };
            if (count($modes) !== 1 || $this->getOption($mode) !== true || $this->arguments
                || array_diff(array_keys($this->options), [$mode, 'application-path', 'pm-config', 'env'], $extra)) {
                throw new InvalidArgumentException('Choose exactly one mode and valid options. See --help.');
            }
            $env = $this->value('env', getenv('APP_ENV') ?: 'development');
            $app = realpath($this->value('application-path', getenv('MCP_APPLICATION_PATH') ?: getcwd()));
            $name = $this->value('pm-config', getenv('PM_CONFIG') ?: 'pm-config.php');
            if (!$app || basename($name) !== $name || !is_file("$app/$name")
                || !in_array($env, ['development', 'testing', 'production'], true)) {
                throw new InvalidArgumentException('Check application path, config basename and environment.');
            }
            $this->output->info("Environment $env");
            $config = $this->readConfig("$app/$name", $env);
            $setup = new Configuration($config);
            foreach ($setup->inventory() as $line) {
                $this->output->writeln($line);
            }
            if ($mode === 'test') {
                $samples = [];
                if ($this->hasOption('sample')) {
                    foreach (explode(',', $this->value('sample')) as $pair) {
                        if (!preg_match('/^([a-z][a-z0-9_]*):([1-9][0-9]{0,17})$/D', $pair, $match)) {
                            throw new InvalidArgumentException('Use --sample=alias:id,...');
                        }
                        $samples[$match[1]] = $match[2];
                    }
                }
                (new Probe($setup->profiles()))->run($samples, fn(string $line) => $this->output->success($line));
                return 0;
            }
            $issues = $setup->runtimeIssues();
            foreach ($issues as $issue) {
                $this->output->warning($issue);
            }
            $draft = !isset($config['mcp']) || $config['mcp'] === [];
            if ($mode === 'check') {
                if ($draft) {
                    throw new InvalidArgumentException('No MCP profiles. Run --install --output=DIR for a disabled draft.');
                }
                Bundle::release($setup->profiles(), 8080);
                $this->output->success('Profile and discovery configuration valid.');
                return $issues ? 1 : 0;
            }
            $port = filter_var($this->value('port', '8080'), FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if (!$port) {
                throw new InvalidArgumentException('Invalid local service port.');
            }
            $dir = rtrim($this->value('output'), '/');
            if ($dir === '' || in_array(basename($dir), ['.', '..'], true)) {
                throw new InvalidArgumentException('Use a new private --output=DIR outside the webroot.');
            }
            $files = $draft ? Bundle::draft($setup->draft()) : Bundle::release($setup->profiles(), $port);
            Bundle::write($dir, $files);
            $this->output->success($draft ? "Disabled draft in $dir. Review before enabling."
                : "Staged in $dir. Deploy only public/ and integrate the separate snippets after review.");
            return 0;
        } catch (InvalidArgumentException | RuntimeException $e) {
            $this->output->error($e->getMessage());
        } catch (\Throwable) {
            $this->output->error('Setup failed. Check config types, JSON and runtime dependencies.');
        }
        return 1;
    }

    private function value(string $key, string $default = ''): string
    {
        $value = $this->getOption($key, $default);
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Expected --$key=VALUE.");
        }
        return $value;
    }

    private function readConfig(string $path, string $env): array
    {
        // Match bin/mcp-server's environment merge. Never echo config output or credentials.
        ob_start();
        try {
            $config = (new Config('php', $path, $env))->read();
            if (!is_array($config)) {
                throw new InvalidArgumentException();
            }
            return $config;
        } catch (\Throwable) {
            throw new RuntimeException('Cannot load SDK configuration. Check pm-config.php and its environment blocks.');
        } finally {
            ob_end_clean();
        }
    }
}
