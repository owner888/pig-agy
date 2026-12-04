<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use PigAgy\AcpModels;

/** The official CLI's model catalogue is never fetched by a picker callback. */
final class ModelsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/pig-agy-models-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testOnlyIdAndLabelRowsAreTakenFromTheClisOutput(): void
    {
        $stdout = "Fetching available models...\n"
            . "gemini-4-neon-high\tGemini 4 Neon (High)\n"
            . "gemini-4-neon-low\tGemini 4 Neon (Low)\n"
            . "plain-model\tPlain Model\n"
            . "\n"
            . "claude-opus-5-5-low\tClaude Opus 5.5 (Low)\n"
            . "not a model row\n"
            . "bad id\tName\n"
            . "bad-label\t\x1b[31mName\n";

        self::assertSame([
            ['id' => 'gemini-4-neon', 'label' => 'Gemini 4 Neon', 'thinkingLevels' => ['low', 'high']],
            ['id' => 'plain-model', 'label' => 'Plain Model', 'thinkingLevels' => []],
            ['id' => 'claude-opus-5-5', 'label' => 'Claude Opus 5.5', 'thinkingLevels' => ['low']]
        ], AcpModels::parse($stdout));
    }

    public function testThePickerNeverRunsTheCliAndStartupWarmsOnlyOnce(): void
    {
        $calls = 0;
        $models = new AcpModels(static function () use (&$calls): string {
            $calls++;
            return "fixture-model\tFixture Model\n";
        });
        self::assertSame([], $models->models());
        self::assertSame([], $models->models());
        self::assertSame(0, $calls);
        $models->warmOnce();
        $models->warmOnce();
        self::assertSame(['fixture-model'], array_column($models->models(), 'id'));
        self::assertSame(1, $calls);
    }

    public function testStartupDoesNotBlockThePickerWhileTheCatalogueIsLoading(): void
    {
        $models = new AcpModels(static function (): string {
            Async::delay(0.03);
            return "fixture-model\tFixture Model\n";
        });
        Async::run(static function () use ($models): void {
            $load = Async::spawn($models->warmOnce(...));
            Async::delay(0.005);
            self::assertSame([], $models->models());
            $load->await();
            self::assertSame(['fixture-model'], array_column($models->models(), 'id'));
        });
    }

    public function testASecondPigUsesTheSavedListAndOnlyAnExplicitRefreshReplacesIt(): void
    {
        $path = $this->directory . '/agy-models.json';
        $calls = 0;
        $fail = false;
        $run = static function () use (&$calls, &$fail): string {
            $calls++;
            if ($fail) {
                throw new RuntimeException('fixture failure');
            }
            return "model-{$calls}\tModel {$calls}\n";
        };
        $first = new AcpModels($run, $path);
        $first->warmOnce();
        self::assertFileExists($path);
        self::assertSame(0600, fileperms($path) & 0777);
        $second = new AcpModels($run, $path);
        $second->warmOnce();
        self::assertSame(['model-1'], array_column($second->models(), 'id'));
        self::assertSame(1, $calls, 'a cache hit never launches the official CLI');
        $before = file_get_contents($path);
        $fail = true;
        try {
            $second->refresh();
            self::fail('Expected refresh failure');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Could not load', $error->getMessage());
        }
        self::assertSame($before, file_get_contents($path));
        self::assertSame(['model-1'], array_column($second->models(), 'id'));
        $fail = false;
        self::assertSame(['model-3'], array_column($second->refresh(), 'id'));
        self::assertSame(['model-3'], array_column((new AcpModels($run, $path))->models(), 'id'));
        self::assertSame(3, $calls);
    }

    public function testSavedCatalogueContainsSeparateThinkingLevels(): void
    {
        $path = $this->directory . '/agy-models.json';
        $models = new AcpModels(static fn (): string => "model-high\tModel (High)\nmodel-low\tModel (Low)\n", $path);
        $models->warmOnce();
        self::assertSame(['version' => 2, 'models' => [['id' => 'model', 'label' => 'Model', 'thinkingLevels' => ['low', 'high']]]], json_decode(file_get_contents($path), true));
        self::assertSame(['low', 'high'], $models->models()[0]->thinkingLevels);
    }

    public function testOldCombinedCacheIsGroupedLocallyWithoutFetchingAgain(): void
    {
        $path = $this->directory . '/agy-models.json';
        file_put_contents($path, json_encode(['version' => 1, 'models' => [
            ['id' => 'model-high', 'label' => 'Model (High)'], ['id' => 'model-low', 'label' => 'Model (Low)'],
        ]]));
        $models = new AcpModels(static fn (): string => throw new RuntimeException('Must not fetch'), $path);
        $models->warmOnce();
        $rows = $models->models();
        self::assertSame(['model'], array_column($rows, 'id'));
        self::assertSame(['low', 'high'], $rows[0]->thinkingLevels);
    }

    public function testAnotherStartupDoesNotFetchWhileTheFirstHoldsTheLock(): void
    {
        $path = $this->directory . '/agy-models.json';
        $lock = fopen($path . '.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $calls = 0;
        $models = new AcpModels(static function () use (&$calls): string {
            $calls++;
            return "fixture\tFixture\n";
        }, $path);
        try {
            $models->warmOnce();
            self::assertSame([], $models->models());
            self::assertSame(0, $calls);
            file_put_contents($path, json_encode(['version' => 1, 'models' => [['id' => 'other', 'label' => 'Other']]]));
        } finally {
            fclose($lock);
        }
        self::assertSame(['other'], array_column($models->models(), 'id'));
        self::assertSame(0, $calls);
    }

    public function testBrokenCacheRequiresExplicitRefreshAndDoesNotRetryFromThePicker(): void
    {
        $path = $this->directory . '/agy-models.json';
        file_put_contents($path, 'broken');
        $calls = 0;
        $models = new AcpModels(static function () use (&$calls): string {
            $calls++;
            return "recovered\tRecovered\n";
        }, $path);
        try {
            $models->warmOnce();
            self::fail('Expected cache failure');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('/agy models refresh', $error->getMessage());
        }
        self::assertSame([], $models->models());
        $models->warmOnce();
        self::assertSame(0, $calls);
        self::assertSame('broken', file_get_contents($path));
        self::assertSame(['recovered'], array_column($models->refresh(), 'id'));
    }

    public function testTheActualStartupHookWarmsTheJsonWithoutBlockingModelSelection(): void
    {
        $binary = $this->directory . '/fixture-agy';
        file_put_contents($binary, <<<'PHP'
            #!/usr/bin/env php
            <?php
            if (array_slice($argv, 1) !== ['models']) { exit(2); }
            file_put_contents(__DIR__ . '/calls', "models\n", FILE_APPEND);
            usleep(80_000);
            echo "fixture-model\tFixture Model\n";
            PHP);
        chmod($binary, 0700);
        $environment = [];
        foreach (['AGY_BIN' => $binary, 'PIG_CODING_AGENT_DIR' => $this->directory, 'PIG_OFFLINE' => null] as $key => $value) {
            $environment[$key] = getenv($key);
            putenv($value === null ? $key : $key . '=' . $value);
        }
        \Pig\CodingAgent\Extensions\ExtensionApi::forgetSessionDeletionHandlers();
        try {
            $api = new \Pig\CodingAgent\Extensions\ExtensionApi($this->directory, 'pig-agy.php');
            (require __DIR__ . '/../extensions/pig-agy.php')($api);
            $store = \Pig\CodingAgent\Session\SessionManager::create($this->directory, $this->directory . '/session.jsonl');
            $session = new \Pig\CodingAgent\Session\AgentSession(new \Pig\Agent\Agent(new \Pig\Agent\AgentOptions()), $this->directory, $store);
            $session->setMode('tui');
            $ui = new \Pig\CodingAgent\Test\Extensions\NoticingUi();
            $ctx = new \Pig\CodingAgent\Extensions\ExtensionContext($this->directory, store: $store, ui: $ui, hasUi: true, session: $session);
            $start = $api->handlers('session_start')[0];
            $models = $api->externalAgents()['agy']->models;
            \Pig\Async\Loop::reset();
            Async::run(function () use ($start, $models, $ctx, $ui): void {
                putenv('PIG_OFFLINE=1');
                $start(new \Pig\CodingAgent\Extensions\Events\SessionStartEvent(), $ctx);
                Async::delay(0.02);
                self::assertFileDoesNotExist($this->directory . '/calls');
                putenv('PIG_OFFLINE');
                $start(new \Pig\CodingAgent\Extensions\Events\SessionStartEvent(), $ctx);
                self::assertSame([], $models(), 'the picker does not wait for the subprocess');
                $path = $this->directory . '/agy-models.json';
                $deadline = microtime(true) + 3;
                while (!is_file($path) && microtime(true) < $deadline) {
                    Async::delay(0.02);
                }
                self::assertFileExists($path, implode(' ', $ui->notices));
                self::assertSame(['fixture-model'], array_column($models(), 'id'));
                $start(new \Pig\CodingAgent\Extensions\Events\SessionStartEvent(), $ctx);
                Async::delay(0.02);
                self::assertSame("models\n", file_get_contents($this->directory . '/calls'));
            });
        } finally {
            \Pig\CodingAgent\Extensions\ExtensionApi::forgetSessionDeletionHandlers();
            \Pig\CodingAgent\Extensions\ExtensionApi::forgetUsageSources();
            foreach ($environment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    public function testFailedInitialFetchIsNotRetriedByThePicker(): void
    {
        $calls = 0;
        $models = new AcpModels(static function () use (&$calls): string {
            if (++$calls === 1) {
                throw new RuntimeException('fixture failure');
            }
            return "recovered\tRecovered\n";
        });
        try {
            $models->warmOnce();
            self::fail('Expected catalogue failure');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Could not load', $error->getMessage());
        }
        $models->warmOnce();
        self::assertSame([], $models->models());
        self::assertSame(1, $calls);
        self::assertSame(['recovered'], array_column($models->refresh(), 'id'));
        self::assertSame(2, $calls);
    }
}
