<?php

declare(strict_types=1);

namespace Hn\Agent\Command;

use Hn\Agent\Domain\AgentTaskRepository;
use Hn\Agent\Service\AgentService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Configuration\Tca\TcaFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsCommand(
    name: 'agent:run',
    description: 'Process pending AI agent tasks',
)]
class AgentRunCommand extends Command
{
    public function __construct(
        private readonly AgentService $agentService,
        private readonly AgentTaskRepository $repository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Process pending AI agent tasks');
        $this->setHelp('Picks up pending agent tasks and processes them through the LLM agent loop. Can also resume failed or in-progress tasks by UID.');
        $this->addOption('task', 't', InputOption::VALUE_REQUIRED, 'Process a specific task by UID (any status except ended)');
        $this->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of pending tasks to process', '10');
        $this->addOption('timeout-seconds', 's', InputOption::VALUE_REQUIRED, 'Seconds without a lease heartbeat after which In Progress tasks count as stranded (e.g. by a PHP timeout) and are reset to Pending before the pending scan. A running task renews its lease every loop iteration, after every tool call and while the LLM response streams (at most every 30 s, on any chunk incl. keepalives; a stream silent for 60 s is aborted). Keep this well above the longest single tool call plus 90 s', '300');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Ensure TCA is loaded
        $tcaFactory = GeneralUtility::getContainer()->get(TcaFactory::class);
        $GLOBALS['TCA'] = $tcaFactory->get();

        $specificTask = $input->getOption('task');
        $limit = (int)$input->getOption('limit');

        if ($specificTask !== null) {
            return $this->processSpecificTask((int)$specificTask, $output);
        }

        $timeoutSeconds = (int)$input->getOption('timeout-seconds');
        $reclaimed = $this->repository->reclaimStaleInProgressTasks($timeoutSeconds);
        if ($reclaimed > 0) {
            $output->writeln(sprintf('Reclaimed %d stale InProgress task(s) (older than %ds).', $reclaimed, $timeoutSeconds));
        }

        return $this->processPendingTasks($limit, $output);
    }

    private function processSpecificTask(int $taskUid, OutputInterface $output): int
    {
        $output->writeln('Processing task #' . $taskUid . '...');

        $iteration = 0;
        $progress = function (string $event, array $data) use ($output, &$iteration) {
            match ($event) {
                'llm_start' => $output->writeln(sprintf('  Iteration %d: calling LLM...', ++$iteration)),
                'assistant_message' => $output->writeln(sprintf(
                    '  Iteration %d: tool_calls=[%s]',
                    $iteration,
                    !empty($data['message']['tool_calls'])
                        ? implode(', ', array_map(fn($tc) => $tc['function']['name'] ?? '?', $data['message']['tool_calls']))
                        : 'none'
                )),
                'tool_start' => $output->writeln(sprintf('    Executing: %s', $data['tool_name'])),
                'tool_result' => $output->writeln(sprintf('    Result: %s (%d chars)', $data['tool_name'], strlen($data['content'] ?? ''))),
                default => null,
            };
        };

        try {
            $this->agentService->run($taskUid, null, $progress);
            $output->writeln('Task #' . $taskUid . ' completed.');
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>Task #' . $taskUid . ' failed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
    }

    private function processPendingTasks(int $limit, OutputInterface $output): int
    {
        $tasks = $this->repository->findPendingTasks($limit);

        if (empty($tasks)) {
            $output->writeln('No pending tasks found.');
            return Command::SUCCESS;
        }

        $output->writeln('Found ' . count($tasks) . ' pending task(s).');
        $hasFailure = false;

        $iteration = 0;
        $progress = function (string $event, array $data) use ($output, &$iteration) {
            match ($event) {
                'llm_start' => $output->write(sprintf('  Iteration %d: ', ++$iteration)),
                'content_delta' => $output->write($data['text'] ?? ''),
                'tool_call_delta' => isset($data['name'])
                    ? $output->write(sprintf('<comment>[%s]</comment>', $data['name']))
                    : null,
                'assistant_message' => $output->writeln(''),
                'tool_start' => $output->writeln(sprintf('    Executing: %s', $data['tool_name'])),
                'tool_result' => $output->writeln(sprintf('    Result: %s (%d chars)', $data['tool_name'], strlen($data['content'] ?? ''))),
                default => null,
            };
        };

        foreach ($tasks as $task) {
            $output->writeln('');
            $output->writeln('Processing: <info>' . $task['title'] . '</info> (#' . $task['uid'] . ')');

            try {
                $this->agentService->run((int)$task['uid'], null, $progress);
                $output->writeln('  Status: <info>ended</info>');
            } catch (\Throwable $e) {
                $output->writeln('  Status: <error>failed</error> — ' . $e->getMessage());
                $hasFailure = true;
            }
        }

        return $hasFailure ? Command::FAILURE : Command::SUCCESS;
    }
}
