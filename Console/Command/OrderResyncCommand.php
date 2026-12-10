<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Console\Command;

use ExpertSender\Ecdp\Service\OrderResyncService;
use ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser;
use ExpertSender\Ecdp\Service\Resync\ResyncResult;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento expertsender:orders:resync (FR-040 - FR-044). Queues only; the cron sends.
 */
class OrderResyncCommand extends Command
{
    public const NAME = 'expertsender:orders:resync';
    public const OPTION_FROM = 'from';
    public const OPTION_TO = 'to';
    public const OPTION_STORE = 'store';
    public const OPTION_DRY_RUN = 'dry-run';
    public const OPTION_FORCE = 'force';

    /**
     * @var \ExpertSender\Ecdp\Service\OrderResyncService
     */
    private $resyncService;

    /**
     * @var \ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser
     */
    private $parser;

    /**
     * @param \ExpertSender\Ecdp\Service\OrderResyncService $resyncService proxy in di.xml
     * @param \ExpertSender\Ecdp\Service\Resync\ResyncOptionsParser $parser
     * @param string|null $name
     */
    public function __construct(
        OrderResyncService $resyncService,
        ResyncOptionsParser $parser,
        ?string $name = null
    ) {
        $this->resyncService = $resyncService;
        $this->parser = $parser;
        parent::__construct($name);
    }

    /**
     * {@inheritdoc}
     */
    protected function configure()
    {
        $this->setName(self::NAME)
            ->setDescription('Queue ExpertSender ECDP order sync tasks for orders created in a date range')
            ->addOption(
                self::OPTION_FROM,
                null,
                InputOption::VALUE_REQUIRED,
                'Start of the range, YYYY-MM-DD or "YYYY-MM-DD HH:MM:SS" (store time zone, inclusive)'
            )
            ->addOption(
                self::OPTION_TO,
                null,
                InputOption::VALUE_REQUIRED,
                'End of the range, YYYY-MM-DD (whole day) or "YYYY-MM-DD HH:MM:SS" (inclusive)'
            )
            ->addOption(self::OPTION_STORE, null, InputOption::VALUE_REQUIRED, 'Store id or code (default: all)')
            ->addOption(self::OPTION_DRY_RUN, null, InputOption::VALUE_NONE, 'Print the counts, queue nothing')
            ->addOption(
                self::OPTION_FORCE,
                null,
                InputOption::VALUE_NONE,
                'Send with AddOrReplace even when the stored hash is equal'
            );

        parent::configure();
    }

    /**
     * {@inheritdoc}
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $from = (string) $input->getOption(self::OPTION_FROM);
        $to = (string) $input->getOption(self::OPTION_TO);
        $store = $input->getOption(self::OPTION_STORE);
        $store = null === $store || '' === trim((string) $store) ? null : trim((string) $store);

        if ('' === $from || '' === $to) {
            $output->writeln('<error>Both --from and --to are required.</error>');

            return Cli::RETURN_FAILURE;
        }

        try {
            $range = $this->parser->parseRange($from, $to);
            $result = $this->resyncService->run(
                $range['from'],
                $range['to'],
                $store,
                (bool) $input->getOption(self::OPTION_DRY_RUN),
                (bool) $input->getOption(self::OPTION_FORCE)
            );
        } catch (\InvalidArgumentException $ex) {
            // The message can echo user input (dates, store code): escape it so it cannot inject console markup.
            $output->writeln('<error>' . OutputFormatter::escape($ex->getMessage()) . '</error>');

            return Cli::RETURN_FAILURE;
        }

        $this->printResult($result, $output);

        return Cli::RETURN_SUCCESS;
    }

    /**
     * Same lines for a dry run and a real run; only the verb differs (FR-041).
     *
     * @param \ExpertSender\Ecdp\Service\Resync\ResyncResult $result
     * @param \Symfony\Component\Console\Output\OutputInterface $output
     * @return void
     */
    private function printResult(ResyncResult $result, OutputInterface $output): void
    {
        $verb = $result->isDryRun() ? 'would be queued' : 'queued';

        foreach ($result->getStores() as $store) {
            $output->writeln(sprintf(
                'Store %s (%s): %d %s, %d skipped (unmapped status)',
                $store['code'],
                $store['timezone'],
                $store['queued'],
                $verb,
                $store['skipped_unmapped']
            ));
        }

        if (null !== $result->getSkippedDeletedStore()) {
            $output->writeln(sprintf('Skipped (store no longer exists): %d', $result->getSkippedDeletedStore()));
        }

        $output->writeln(sprintf(
            'Total: %d %s, %d skipped',
            $result->getTotalQueued(),
            $verb,
            $result->getTotalSkipped()
        ));
    }
}
