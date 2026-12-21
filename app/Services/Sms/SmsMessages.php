<?php

namespace App\Services\Sms;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\Payments\ReceiptPdf;
use App\Support\Money;
use App\Support\PaymentInstructions;
use App\Support\TenantAppLinks;

/**
 * The words of every SMS (bills, receipts, invitations), in one place. Plain GSM-7 characters only (no en dashes or
 * curly quotes): one character outside it makes every part of the SMS hold 70 characters instead of 160.
 */
class SmsMessages
{
    public function bill(Invoice $invoice): string
    {
        $invoice->loadMissing(['tenant', 'unit.property', 'account']);
        $currency = $invoice->account->currency;

        $text = "Hi {$invoice->tenant->first_name}, your {$invoice->account->name} bill for House {$invoice->unit->unit_number}"
            .' ('.$invoice->period_start->format('j M').' - '.$invoice->period_end->format('j M Y').') is '
            .Money::format($invoice->amountToPay(), $currency).', due '.$invoice->due_date->format('j M Y').'.';

        if ($pay = PaymentInstructions::short($invoice->unit->property->payment_details, $invoice->unit->unit_number)) {
            $text .= " {$pay}.";
        }

        return self::gsm($text.' Bill '.$invoice->invoice_number.': '.TenantAppLinks::portal().'/bills/'.$invoice->id);
    }

    public function receipt(Payment $payment): string
    {
        $payment->loadMissing(ReceiptPdf::WITH);
        $account = $payment->account;

        return self::gsm("Hi {$payment->tenant->first_name}, {$account->name} received "
            .Money::format($payment->amount, $account->currency).' on '
            .$payment->paid_at->timezone($account->timezone)->format('j M Y')
            .'. Receipt '.$payment->receipt_number.'. '.ReceiptPdf::balanceSentence($payment).'.');
    }

    public function invitation(Tenant $tenant, string $rawToken): string
    {
        $tenant->loadMissing(['account', 'activeLease.unit.property']);
        $unit = $tenant->activeLease?->unit;
        $home = $unit ? " for House {$unit->unit_number}, {$unit->property->name}" : '';

        return self::gsm("Hi {$tenant->first_name}, {$tenant->account->name} set up your Rentflow account{$home}."
            .' Choose your password here (expires in 3 days): '.TenantAppLinks::portal().'/invite/'.$rawToken);
    }

    /** Swap the usual non-GSM characters (typed into names, en dashes) for plain ones. */
    public static function gsm(string $text): string
    {
        return strtr($text, [
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2018}" => "'", "\u{2019}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"', "\u{2026}" => '...', "\u{00A0}" => ' ', "\u{00B7}" => '-',
        ]);
    }
}
