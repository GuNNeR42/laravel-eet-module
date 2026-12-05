<?php

declare(strict_types=1);

namespace Gunner42\LaravelEetModule\Console\Commands;

use Gunner42\LaravelEetModule\Actions\WithdrawSale;
use Gunner42\LaravelEetModule\Exceptions\InvalidConfiguration;
use Gunner42\LaravelEetModule\Exceptions\SaleLocked;
use Gunner42\LaravelEetModule\Exceptions\SaleNotWithdrawable;
use Gunner42\LaravelEetModule\Models\Sale;
use Gunner42\LaravelEetModule\Services\ConfigurationValidator;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Throwable;

/**
 * Withdraws one unsent sale after a confirmation (R119).
 */
final class WithdrawCommand extends Command
{
    protected $signature = 'eet:withdraw
        {sale : ID of the sale to withdraw}
        {--force : Withdraw without asking for confirmation}';

    protected $description = 'Withdraw an unconfirmed sale from which no message was sent.';

    public function handle(ConfigurationValidator $configuration, WithdrawSale $withdraw): int
    {
        try {
            $configuration->forWithdrawal();
        } catch (InvalidConfiguration $exception) {
            $this->error("Invalid configuration: laravel-eet-module.{$exception->key}");

            return self::FAILURE;
        }

        $id = $this->argument('sale');
        $sale = is_string($id) && ctype_digit($id) ? Sale::query()->find((int) $id) : null;

        if (! $sale instanceof Sale) {
            $this->error('Sale '.(is_string($id) ? $id : '').' does not exist.');

            return self::FAILURE;
        }

        if (! $sale->isWithdrawable()) {
            return $this->notWithdrawable($sale);
        }

        $this->line("Sale: {$sale->id}");
        $this->line("EIČ: {$sale->eic}");
        $this->line("Sequence number: {$sale->sequence_number}");
        $this->line("Occurred at: {$sale->occurred_at}");
        $this->line("Total amount: {$sale->total_amount->toEetString()}");
        $this->line("Status: {$sale->status->value}");

        if ($this->option('force') !== true && (! $this->input->isInteractive() || ! $this->confirm("Withdraw sale {$sale->id}? It will never be sent to EET."))) {
            $this->line('Nothing was withdrawn.');

            return self::FAILURE;
        }

        try {
            $withdraw->handle($sale);
        } catch (SaleNotWithdrawable) {
            return $this->notWithdrawable($sale);
        } catch (SaleLocked) {
            $this->error("Sale {$sale->id} is being sent right now; nothing was withdrawn.");

            return self::FAILURE;
        } catch (InvalidConfiguration $exception) {
            $this->error("Invalid configuration: laravel-eet-module.{$exception->key}");

            return self::FAILURE;
        } catch (Throwable $exception) {
            // also a host listener exception of SaleWithdrawn (R53, R113)
            app(ExceptionHandler::class)->report($exception);
            $this->error("Sale {$sale->id} failed with an unexpected error; see the application log.");

            return self::FAILURE;
        }

        $this->info("Sale {$sale->id} was withdrawn.");

        return self::SUCCESS;
    }

    private function notWithdrawable(Sale $sale): int
    {
        $this->error("Sale {$sale->id} cannot be withdrawn: a message may have been sent for it, or it is not unconfirmed.");

        return self::FAILURE;
    }
}
