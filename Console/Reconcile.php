<?php

declare(strict_types=1);

namespace KnownOnline\MercadoPagoReconcile\Console;

use KnownOnline\MercadoPagoReconcile\Model\Reconciler;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Console\Cli;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Reconcile extends Command
{
    private const OPT_ORDERS = 'orders';
    private const OPT_DRY_RUN = 'dry-run';
    private const OPT_MAX_AGE_HOURS = 'max-age-hours';
    private const OPT_LIMIT = 'limit';

    /**
     * @param State $state
     * @param Reconciler $reconciler
     */
    public function __construct(
        private readonly State $state,
        private readonly Reconciler $reconciler
    ) {
        parent::__construct();
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('knownonline:mp:reconcile')
            ->setDescription('Registers the payment of pending Mercado Pago orders that are approved in Mercado Pago')
            ->addOption(self::OPT_ORDERS, null, InputOption::VALUE_REQUIRED, 'Order increment ids separated by ";"')
            ->addOption(self::OPT_DRY_RUN, null, InputOption::VALUE_NONE, 'Only ask Mercado Pago; do not modify orders')
            ->addOption(self::OPT_MAX_AGE_HOURS, null, InputOption::VALUE_REQUIRED, 'Maximum order age (hours)', '72')
            ->addOption(self::OPT_LIMIT, null, InputOption::VALUE_REQUIRED, 'Maximum number of orders', '300');

        parent::configure();
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(Area::AREA_ADMINHTML);
        } catch (\Exception $e) {
            // The area was already set.
            unset($e);
        }

        $dryRun = (bool) $input->getOption(self::OPT_DRY_RUN);
        $incrementIds = array_values(array_filter(array_map(
            'trim',
            explode(';', (string) $input->getOption(self::OPT_ORDERS))
        )));

        $orders = $this->reconciler->findCandidates(
            max(1, (int) $input->getOption(self::OPT_MAX_AGE_HOURS)),
            0,
            max(1, (int) $input->getOption(self::OPT_LIMIT)),
            $incrementIds
        );

        $output->writeln(sprintf(
            '<info>%s - %d candidate order(s)</info>',
            $dryRun ? 'DRY-RUN' : 'REAL',
            count($orders)
        ));

        $found = [];
        foreach ($orders as $order) {
            $found[] = (string) $order->getIncrementId();
            $r = $this->reconciler->reconcile($order, $dryRun);
            $output->writeln(sprintf(
                '%s | MP %s | mp_status=%s | %s %s',
                $r['increment_id'],
                $r['mp_payment_id'] ?: '-',
                $r['mp_status'] ?: '-',
                $r['result'],
                $r['detail']
            ));
        }

        foreach (array_diff($incrementIds, $found) as $missing) {
            $output->writeln("<comment>{$missing}: not found, or not a new/pending Mercado Pago order</comment>");
        }

        return Cli::RETURN_SUCCESS;
    }
}
