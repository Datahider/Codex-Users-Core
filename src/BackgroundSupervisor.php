<?php

declare(strict_types=1);

namespace CodexRuntime;

use CodexRuntime\ManagerQueue\EventRepository;
use losthost\BackgroundProcess\BackgroundProcess;
use RuntimeException;

final class BackgroundSupervisor
{
    public function __construct(
        private Config $config,
        private Logger $logger,
        private string $configPath
    ) {
    }

    public function ensureStarted(): void
    {
        $paths = new RuntimePaths($this->config);
        if (!(bool) $this->config->get('background', 'enabled', true)) {
            return;
        }

        $this->ensureWorker(
            'router_ingress_worker',
            (string) $this->config->get('background', 'router_ingress_worker_pid_file', $paths->workerPidFile('router_ingress_worker')),
            $this->workerBootstrapCode('router_ingress_worker'),
            (string) $this->config->get('router', 'lock_file', $paths->workerLockFile('router_ingress_worker'))
        );

        if (!$this->hasActiveManagerWorker()) {
            $requeued = (new EventRepository($this->config))->requeueAllRunning();
            if ($requeued !== []) {
                $this->logger->info('Requeued stale manager events', ['event_ids' => $requeued]);
            }
            $this->startManagerWorker();
        }

        $this->ensureWorker(
            'exec_watcher',
            (string) $this->config->get('background', 'exec_watcher_pid_file', $paths->workerPidFile('exec_watcher')),
            $this->workerBootstrapCode('exec_watcher'),
            (string) $this->config->get('exec_watcher', 'lock_file', $paths->workerLockFile('exec_watcher'))
        );

        $this->ensureWorker(
            'command_watcher',
            (string) $this->config->get('background', 'command_watcher_pid_file', $paths->workerPidFile('command_watcher')),
            $this->workerBootstrapCode('command_watcher'),
            (string) $this->config->get('command_watcher', 'lock_file', $paths->workerLockFile('command_watcher'))
        );

        $this->ensureWorker(
            'control_watcher',
            (string) $this->config->get('background', 'control_watcher_pid_file', $paths->workerPidFile('control_watcher')),
            $this->workerBootstrapCode('control_watcher'),
            (string) $this->config->get('control_queue', 'lock_file', $paths->workerLockFile('control_watcher'))
        );

        $this->ensureWorker(
            'scheduler_worker',
            (string) $this->config->get('background', 'scheduler_worker_pid_file', $paths->workerPidFile('scheduler_worker')),
            $this->workerBootstrapCode('scheduler_worker'),
            (string) $this->config->get('scheduled_queue', 'lock_file', $paths->workerLockFile('scheduler_worker'))
        );

    }

    public function startManagerWorker(): void
    {
        $paths = new RuntimePaths($this->config);
        $this->startWorkerProcess(
            'manager_worker',
            $paths->workerPidFile('manager_worker'),
            $this->workerBootstrapCode('manager_worker'),
            false
        );
    }

    private function ensureWorker(string $name, string $pidFile, string $bootstrapCode, ?string $lockFile = null): void
    {
        if ($this->isPidAlive($pidFile) || ($lockFile !== null && $this->isLockHeld($lockFile))) {
            return;
        }

        $this->startWorkerProcess($name, $pidFile, $bootstrapCode, true);
    }

    private function startWorkerProcess(string $name, string $pidFile, string $bootstrapCode, bool $write_pid_file): void
    {
        $configPath = realpath($this->configPath);
        $projectRoot = realpath(__DIR__ . '/..');
        $bootstrapPath = realpath(__DIR__ . '/bootstrap.php');
        if ($configPath === false || $projectRoot === false || $bootstrapPath === false) {
            throw new RuntimeException("Cannot resolve worker paths for {$name}");
        }

        $dir = dirname($pidFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $logDir = $projectRoot . '/var/log';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }
        $logFile = $logDir . '/' . basename($pidFile, '.pid') . '.log';

        $process = BackgroundProcess::create($bootstrapCode)->run(
            $projectRoot,
            $bootstrapPath,
            $configPath,
            $logFile
        );
        $pid = $process->getPid();
        if ($write_pid_file) {
            file_put_contents($pidFile, (string) $pid);
        }
        $this->logger->info('Started background worker', [
            'worker' => $name,
            'pid' => $pid,
        ]);
    }

    private function hasActiveManagerWorker(): bool
    {
        $paths = new RuntimePaths($this->config);
        $max_workers = (int) $this->config->get('manager_queue', 'max_workers', 1);
        if ($max_workers < 1) {
            throw new RuntimeException('manager_queue.max_workers must be greater than zero');
        }

        if (!is_dir($paths->runDir()) && !mkdir($paths->runDir(), 0775, true) && !is_dir($paths->runDir())) {
            throw new RuntimeException("Cannot create directory {$paths->runDir()}");
        }

        for ($slot_number = 1; $slot_number <= $max_workers; $slot_number++) {
            $path = $paths->managerWorkerSlotFile($slot_number);
            $handle = fopen($path, 'c+e');
            if ($handle === false) {
                throw new RuntimeException("Cannot open {$path}");
            }

            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                return true;
            }

            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return false;
    }

    private function workerBootstrapCode(string $worker): string
    {
        return match ($worker) {
            'manager_worker' => <<<'PHP'
<?php
chdir(%s);
require %s;
use CodexRuntime\ActiveTurnRegistry;
use CodexRuntime\BackgroundSupervisor;
use CodexRuntime\Attachment\CurlFileDownloadHttpClient;
use CodexRuntime\Attachment\FilesIoannidisAttachmentDownloader;
use CodexRuntime\Attachment\VoiceAttachmentProcessor;
use CodexRuntime\Attachment\InboundAttachmentLocalizer;
use CodexRuntime\Audio\CurlTranscriptionHttpClient;
use CodexRuntime\Audio\GptAudioTranscriber;
use CodexRuntime\Audio\UnavailableAudioTranscriber;
use CodexRuntime\Config;
use CodexRuntime\CodexProcess;
use CodexRuntime\ClaudeProcess;
use CodexRuntime\CodexAppServerRateLimitsProvider;
use CodexRuntime\JsonFileStore;
use CodexRuntime\Logger;
use CodexRuntime\LimitMonitor;
use CodexRuntime\SystemClock;
use CodexRuntime\ManagerQueue\EventRepository;
use CodexRuntime\ManagerWorker;
use CodexRuntime\OptionalFeatureConfig;
use CodexRuntime\Router\ApiClient;
use CodexRuntime\Router\CurlHttpClient;
use CodexRuntime\Router\RouterStatusMessageService;
use CodexRuntime\Router\RouterTransportClient;
use CodexRuntime\Router\RouterDeliveryClient;
use CodexRuntime\RuntimePaths;
use CodexRuntime\TextFinalDeliveryService;
use CodexRuntime\WorkerShutdownFlag;
use CodexRuntime\Document\FileExchangeApiClient;
use CodexRuntime\Voice\CodexLunaVoiceSuitabilityClassifier;
use CodexRuntime\Voice\CurlSpeechHttpClient;
use CodexRuntime\Voice\OpenAiSpeechSynthesizer;
use CodexRuntime\Voice\UnavailableVoiceFinalDeliveryService;
use CodexRuntime\Voice\VoiceFinalDeliveryService;
use CodexRuntime\Voice\VoiceFinalPlanner;
use CodexRuntime\Voice\VoicePreferenceStore;
use CodexRuntime\Voice\VoiceResponseModeStore;
use CodexRuntime\Voice\VoiceSender;
$configPath = %3$s;
$config = Config::fromFile($configPath);
$paths = new RuntimePaths($config);
$logger = new Logger((string) $config->get('storage', 'log_file', $paths->logFile()));
$events = new EventRepository($config);
$stateStore = new JsonFileStore((string) $config->get('storage', 'manager_state_file', $paths->managerStateFile()));
$api = new ApiClient(
    (string) $config->require('router', 'base_url'),
    (string) $config->require('router', 'core_token'),
    CurlHttpClient::fromConfig($config)
);
$retrySeconds = (int) $config->get('router', 'retry_unavailable_after_seconds', 15);
$transport = new RouterTransportClient($api, $logger, $retrySeconds);
$statusMessages = new RouterStatusMessageService($config, $transport);
$shutdown = new WorkerShutdownFlag($config, 'background', 'manager_worker_shutdown_flag_file', $paths->workerShutdownFlagFile('manager_worker'));
$activeTurn = new ActiveTurnRegistry($paths->activeTurnFile());
$codex = new CodexProcess($config, $logger, $activeTurn, $configPath);
$claude = new ClaudeProcess($config, $logger, $activeTurn, $configPath);
$features = new OptionalFeatureConfig($config);
$attachmentDownloader = new FilesIoannidisAttachmentDownloader(new CurlFileDownloadHttpClient());
$missingTranscription = $features->missingTranscriptionValues();
$transcriber = $missingTranscription === []
    ? new GptAudioTranscriber(
        (string) $config->require('transcription', 'api_key'),
        (string) $config->require('transcription', 'model'),
        new CurlTranscriptionHttpClient()
    )
    : new UnavailableAudioTranscriber($missingTranscription);
$voiceAttachments = new VoiceAttachmentProcessor(
    $attachmentDownloader,
    $transcriber
);
$attachmentLocalizer = new InboundAttachmentLocalizer($attachmentDownloader, $paths->attachmentsDir());
$limitMonitor = new LimitMonitor($config, new CodexAppServerRateLimitsProvider($config), $transport, new SystemClock());
$modeStore = new VoiceResponseModeStore($paths->voiceResponseModesFile());
$missingVoice = $features->missingVoiceResponseValues();
if ($missingVoice !== []) {
    $finalDelivery = new UnavailableVoiceFinalDeliveryService($modeStore, new TextFinalDeliveryService($limitMonitor), $missingVoice);
} else {
    $allowedVoices = $config->requireList('voice_response', 'allowed_voices');
    $preference = new VoicePreferenceStore($paths->voicePreferenceFile(), (string) $config->require('voice_response', 'default_voice'), array_map('strval', $allowedVoices));
    $synthesizer = new OpenAiSpeechSynthesizer(
        (string) $config->require('transcription', 'api_key'),
        (string) $config->require('speech', 'model'),
        $paths->tmpDir(),
        new CurlSpeechHttpClient()
    );
    $voiceSender = new VoiceSender(
        new FileExchangeApiClient((string) $config->require('file_exchange', 'base_url'), (string) $config->require('file_exchange', 'token')),
        new RouterDeliveryClient($api, $logger, $retrySeconds)
    );
    $finalDelivery = new VoiceFinalDeliveryService(
        new VoiceFinalPlanner($config, $modeStore, new CodexLunaVoiceSuitabilityClassifier($config, $paths->tmpDir())),
        $preference,
        $synthesizer,
        $voiceSender,
        $limitMonitor
    );
}
$startStandby = static function () use ($config, $logger, $configPath): void {
    (new BackgroundSupervisor($config, $logger, $configPath))->startManagerWorker();
};
$worker = new ManagerWorker($config, $logger, $events, $stateStore, $statusMessages, $shutdown, $transport, $codex, $voiceAttachments, $attachmentLocalizer, $limitMonitor, $finalDelivery, $startStandby, $claude);
$worker->run();
PHP,
            'router_ingress_worker' => <<<'PHP'
<?php
chdir(%s);
require %s;
use CodexRuntime\Config;
use CodexRuntime\ControlIngress;
use CodexRuntime\ControlQueue\CommandRepository;
use CodexRuntime\JsonFileStore;
use CodexRuntime\Logger;
use CodexRuntime\ManagerQueue\EventRepository;
use CodexRuntime\Mcp\TransportToolStore;
use CodexRuntime\Router\ApiClient;
use CodexRuntime\Router\CoreEventSource;
use CodexRuntime\Router\CurlHttpClient;
use CodexRuntime\Router\RouterIngressWorker;
use CodexRuntime\RuntimePaths;
use CodexRuntime\WorkerShutdownFlag;
$config = Config::fromFile(%s);
$paths = new RuntimePaths($config);
$logger = new Logger((string) $config->get('storage', 'log_file', $paths->logFile()));
$source = new CoreEventSource(new ApiClient(
    (string) $config->require('router', 'base_url'),
    (string) $config->require('router', 'core_token'),
    CurlHttpClient::fromConfig($config)
));
$events = new EventRepository($config);
$controls = new ControlIngress(new CommandRepository($config));
$stateStore = new JsonFileStore((string) $config->get('router', 'state_file', $paths->routerStateFile()));
$shutdown = new WorkerShutdownFlag($config, 'background', 'router_ingress_worker_shutdown_flag_file', $paths->workerShutdownFlagFile('router_ingress_worker'));
$toolStore = new TransportToolStore($paths->transportToolsDir(), $logger);
$worker = new RouterIngressWorker($config, $logger, $source, $events, $controls, $stateStore, $shutdown, $toolStore);
$worker->run();
PHP,
            'command_watcher' => <<<'PHP'
<?php
chdir(%s);
require %s;
use CodexRuntime\CommandWatcher\CommandRunner;
use CodexRuntime\CommandWatcher\JobRepository;
use CodexRuntime\CommandWatcher\Watcher;
use CodexRuntime\Config;
use CodexRuntime\Logger;
use CodexRuntime\ManagerQueue\EventRepository;
use CodexRuntime\ProjectsRegistry;
use CodexRuntime\RuntimePaths;
use CodexRuntime\WorkerShutdownFlag;
$config = Config::fromFile(%s);
$paths = new RuntimePaths($config);
$logger = new Logger((string) $config->get('storage', 'log_file', $paths->logFile()));
$jobs = new JobRepository($config, 'command');
$runner = new CommandRunner($config, 'command_watcher');
$projects = new ProjectsRegistry($config);
$shutdown = new WorkerShutdownFlag($config, 'background', 'command_watcher_shutdown_flag_file', $paths->workerShutdownFlagFile('command_watcher'));
$managerEvents = new EventRepository($config);
$watcher = new Watcher($config, $logger, $jobs, $runner, $projects, $shutdown, $managerEvents, 'command_watcher', 'command watcher');
$watcher->run();
PHP,
            'control_watcher' => <<<'PHP'
<?php
chdir(%s);
require %s;
use CodexRuntime\ActiveTurnRegistry;
use CodexRuntime\CodexSessionCatalog;
use CodexRuntime\CodexAppServerRateLimitsProvider;
use CodexRuntime\Config;
use CodexRuntime\ControlQueue\CommandRepository;
use CodexRuntime\ControlWatcher;
use CodexRuntime\JsonFileStore;
use CodexRuntime\Logger;
use CodexRuntime\LimitMonitor;
use CodexRuntime\SystemClock;
use CodexRuntime\ManagerQueue\EventRepository;
use CodexRuntime\OptionalFeatureConfig;
use CodexRuntime\Router\ApiClient;
use CodexRuntime\Router\CurlHttpClient;
use CodexRuntime\Router\RouterTransportClient;
use CodexRuntime\Router\RouterTransportEnrollmentService;
use CodexRuntime\Router\RouterProviderEnrollmentService;
use CodexRuntime\Router\RouterDeliveryClient;
use CodexRuntime\RuntimePaths;
use CodexRuntime\TransportMessageIngress;
use CodexRuntime\WorkerShutdownFlag;
use CodexRuntime\Document\FileExchangeApiClient;
use CodexRuntime\Voice\CurlSpeechHttpClient;
use CodexRuntime\Voice\OpenAiSpeechSynthesizer;
use CodexRuntime\Voice\UnavailableVoiceCommandService;
use CodexRuntime\Voice\VoiceCommandService;
use CodexRuntime\Voice\VoicePreferenceStore;
use CodexRuntime\Voice\VoiceSender;
$config = Config::fromFile(%s);
$paths = new RuntimePaths($config);
$logger = new Logger((string) $config->get('storage', 'log_file', $paths->logFile()));
$commands = new CommandRepository($config);
$activeTurn = new ActiveTurnRegistry($paths->activeTurnFile());
$stateStore = new JsonFileStore((string) $config->get('storage', 'manager_state_file', $paths->managerStateFile()));
$api = new ApiClient(
    (string) $config->require('router', 'base_url'),
    (string) $config->require('router', 'core_token'),
    CurlHttpClient::fromConfig($config)
);
$retrySeconds = (int) $config->get('router', 'retry_unavailable_after_seconds', 15);
$transport = new RouterTransportClient($api, $logger, $retrySeconds);
$transportEnrollment = new RouterTransportEnrollmentService($api);
$providerEnrollment = new RouterProviderEnrollmentService($api);
$ingress = new TransportMessageIngress(new EventRepository($config));
$sessions = new CodexSessionCatalog();
$shutdown = new WorkerShutdownFlag($config, 'background', 'control_watcher_shutdown_flag_file', $paths->workerShutdownFlagFile('control_watcher'));
$limitMonitor = new LimitMonitor($config, new CodexAppServerRateLimitsProvider($config), $transport, new SystemClock());
$missingVoice = (new OptionalFeatureConfig($config))->missingVoiceResponseValues();
if ($missingVoice !== []) {
    $voiceCommands = new UnavailableVoiceCommandService($missingVoice);
} else {
    $allowedVoices = $config->requireList('voice_response', 'allowed_voices');
    $preference = new VoicePreferenceStore($paths->voicePreferenceFile(), (string) $config->require('voice_response', 'default_voice'), array_map('strval', $allowedVoices));
    $synthesizer = new OpenAiSpeechSynthesizer(
        (string) $config->require('transcription', 'api_key'),
        (string) $config->require('speech', 'model'),
        $paths->tmpDir(),
        new CurlSpeechHttpClient()
    );
    $voiceSender = new VoiceSender(
        new FileExchangeApiClient((string) $config->require('file_exchange', 'base_url'), (string) $config->require('file_exchange', 'token')),
        new RouterDeliveryClient($api, $logger, $retrySeconds)
    );
    $voiceCommands = new VoiceCommandService($preference, $synthesizer, $voiceSender, $paths->voiceSamplesDir());
}
$watcher = new ControlWatcher($config, $logger, $commands, $activeTurn, $stateStore, $transport, $ingress, $sessions, $shutdown, $limitMonitor, $voiceCommands, null, null, null, null, $transportEnrollment, $providerEnrollment);
$watcher->run();
PHP,
            'exec_watcher' => <<<'PHP'
<?php
chdir(%s);
require %s;
use CodexRuntime\CommandWatcher\CommandRunner;
use CodexRuntime\CommandWatcher\JobRepository;
use CodexRuntime\CommandWatcher\Watcher;
use CodexRuntime\Config;
use CodexRuntime\Logger;
use CodexRuntime\ProjectsRegistry;
use CodexRuntime\RuntimePaths;
use CodexRuntime\WorkerShutdownFlag;
$config = Config::fromFile(%s);
$paths = new RuntimePaths($config);
$logger = new Logger((string) $config->get('storage', 'log_file', $paths->logFile()));
$jobs = new JobRepository($config, 'exec');
$runner = new CommandRunner($config, 'exec_watcher');
$projects = new ProjectsRegistry($config);
$shutdown = new WorkerShutdownFlag($config, 'background', 'exec_watcher_shutdown_flag_file', $paths->workerShutdownFlagFile('exec_watcher'));
$watcher = new Watcher($config, $logger, $jobs, $runner, $projects, $shutdown, null, 'exec_watcher', 'exec watcher');
$watcher->run();
PHP,
            'scheduler_worker' => <<<'PHP'
<?php
chdir(%s);
require %s;
use CodexRuntime\CommandWatcher\JobRepository;
use CodexRuntime\Config;
use CodexRuntime\Logger;
use CodexRuntime\ManagerQueue\EventRepository;
use CodexRuntime\RuntimePaths;
use CodexRuntime\ScheduledQueue\ScheduledJobRepository;
use CodexRuntime\SchedulerWorker;
use CodexRuntime\WorkerShutdownFlag;
$config = Config::fromFile(%s);
$paths = new RuntimePaths($config);
$logger = new Logger((string) $config->get('storage', 'log_file', $paths->logFile()));
$scheduledJobs = new ScheduledJobRepository($config);
$commandJobs = new JobRepository($config, 'command');
$managerEvents = new EventRepository($config);
$shutdown = new WorkerShutdownFlag($config, 'background', 'scheduler_worker_shutdown_flag_file', $paths->workerShutdownFlagFile('scheduler_worker'));
$worker = new SchedulerWorker($config, $logger, $scheduledJobs, $commandJobs, $managerEvents, $shutdown);
$worker->run();
PHP,
            default => throw new RuntimeException("Unknown worker {$worker}"),
        };
    }

    private function isPidAlive(string $pidFile): bool
    {
        if (!is_file($pidFile)) {
            return false;
        }

        $pid = (int) trim((string) file_get_contents($pidFile));
        if ($pid <= 0) {
            return false;
        }

        if ($this->isPidZombie($pid)) {
            return false;
        }

        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        $output = [];
        $code = 1;
        exec('ps -p ' . (int) $pid, $output, $code);

        return $code === 0 && count($output) > 1;
    }

    private function isPidZombie(int $pid): bool
    {
        $output = [];
        $code = 1;
        exec('ps -o stat= -p ' . $pid, $output, $code);
        if ($code !== 0 || $output === []) {
            return false;
        }

        $stat = strtoupper(trim((string) ($output[0] ?? '')));

        return $stat !== '' && $stat[0] === 'Z';
    }

    private function isLockHeld(string $lockFile): bool
    {
        $dir = dirname($lockFile);
        if (!is_dir($dir)) {
            return false;
        }

        $handle = fopen($lockFile, 'c+');
        if ($handle === false) {
            return false;
        }

        $lockHeld = !flock($handle, LOCK_EX | LOCK_NB);
        if (!$lockHeld) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $lockHeld;
    }
}
