<?php

namespace App\Services;

use App\Models\CountryPricing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CurrencyExchangeService
{
    /**
     * Cache key for USD exchange rates.
     */
    const CACHE_KEY = 'exchange_rates_usd_v2';

    /**
     * Cache duration: 24 hours.
     */
    const CACHE_TTL = 86400;

    /**
     * Reliable hardcoded fallback exchange rates relative to 1 USD.
     * Used when external rate APIs are unavailable.
     */
    const FALLBACK_RATES = [
        'USD' => 1.0,
        'INR' => 83.50,
        'GHS' => 15.50,
        'NGN' => 1550.00,
        'ZAR' => 18.25,
        'MWK' => 1750.00,
        'GBP' => 0.79,
        'EUR' => 0.92,
        'CAD' => 1.36,
        'AUD' => 1.53,
        'AED' => 3.67,
        'KES' => 129.50,
        'JPY' => 152.00,
        'CNY' => 7.24,
        'SGD' => 1.34,
        'NZD' => 1.68,
        'CHF' => 0.88,
        'BRL' => 5.45,
        'MXN' => 18.50,
        'PKR' => 278.00,
        'BDT' => 117.50,
        'PHP' => 58.00,
        'IDR' => 15900.00,
        'MYR' => 4.68,
        'EGP' => 47.80,
        'SAR' => 3.75,
        'QAR' => 3.64,
        'KWD' => 0.31,
        'UGX' => 3720.00,
        'TZS' => 2600.00,
        'RWF' => 1315.00,
        'ZMW' => 26.50,
        'SEK' => 10.60,
        'NOK' => 10.80,
        'DKK' => 6.85,
        'PLN' => 3.95,
        'TRY' => 32.50,
    ];

    /**
     * Normalize any currency symbol or label into a canonical ISO-4217 code.
     */
    public static function normalizeCurrencyCode(?string $currencyCode): string
    {
        if (empty($currencyCode)) {
            return 'USD';
        }

        $raw = trim($currencyCode);
        $upper = strtoupper($raw);

        return match ($upper) {
            'GH₵', '₵', 'GHS', 'GHC', 'CEDI', 'CEDIS' => 'GHS',
            '$', 'US$', 'USD' => 'USD',
            '₹', 'INR', 'RS', 'RS.' => 'INR',
            '₦', 'NGN' => 'NGN',
            '£', 'GBP' => 'GBP',
            '€', 'EUR' => 'EUR',
            'R', 'ZAR' => 'ZAR',
            'KSH', 'KES' => 'KES',
            'MK', 'MWK' => 'MWK',
            default => $upper,
        };
    }

    /**
     * Get fallback exchange rate for a given currency code.
     */
    public static function getFallbackRate(?string $currencyCode): float
    {
        if (empty($currencyCode)) {
            return 1.0;
        }
        $code = static::normalizeCurrencyCode($currencyCode);
        return self::FALLBACK_RATES[$code] ?? 1.0;
    }

    /**
     * Get all cached exchange rates relative to USD.
     */
    public static function getAllRates(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
                // 1. Try Primary live exchange rate API (open.er-api.com)
                try {
                    $response = Http::timeout(3)->get('https://open.er-api.com/v6/latest/USD');
                    if ($response->successful()) {
                        $json = $response->json();
                        if (!empty($json['rates']) && is_array($json['rates'])) {
                            return array_change_key_case($json['rates'], CASE_UPPER);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('CurrencyExchangeService Primary API error: ' . $e->getMessage());
                }

                // 2. Try Secondary live exchange rate API (exchangerate-api.com)
                try {
                    $response = Http::timeout(3)->get('https://api.exchangerate-api.com/v4/latest/USD');
                    if ($response->successful()) {
                        $json = $response->json();
                        if (!empty($json['rates']) && is_array($json['rates'])) {
                            return array_change_key_case($json['rates'], CASE_UPPER);
                        }
                    }
                } catch (\Throwable $e) {
                    Log::warning('CurrencyExchangeService Secondary API error: ' . $e->getMessage());
                }

                // 3. Fallback to database configured exchange rates
                $dbRates = [];
                try {
                    $pricings = CountryPricing::where('is_active', true)
                        ->whereNotNull('currency_code')
                        ->where('exchange_rate', '>', 0)
                        ->get(['currency_code', 'exchange_rate']);

                    foreach ($pricings as $p) {
                        $dbRates[static::normalizeCurrencyCode($p->currency_code)] = (float) $p->exchange_rate;
                    }
                } catch (\Throwable $e) {}

                return array_merge(self::FALLBACK_RATES, $dbRates);
            });
        } catch (\Throwable $e) {
            return self::FALLBACK_RATES;
        }
    }

    /**
     * Get exchange rate for a given currency code relative to 1 USD.
     * Prefers live cached FX rates, falling back to CountryPricing DB config and static defaults.
     */
    public static function getExchangeRate(?string $currencyCode): float
    {
        if (empty($currencyCode)) {
            return 1.0;
        }

        $code = static::normalizeCurrencyCode($currencyCode);
        if ($code === 'USD') {
            return 1.0;
        }

        // 1. Prefer live cached FX rates (open.er-api.com / exchangerate-api.com)
        $rates = static::getAllRates();
        if (isset($rates[$code]) && (float) $rates[$code] > 0) {
            return (float) $rates[$code];
        }

        // 2. Fallback to active CountryPricing exchange_rate in DB
        try {
            $configuredRate = CountryPricing::where('is_active', true)
                ->where(function ($q) use ($code) {
                    $q->where('currency_code', $code)
                      ->orWhere('country_code', $code);
                })
                ->whereNotNull('exchange_rate')
                ->where('exchange_rate', '>', 0)
                ->value('exchange_rate');

            if ($configuredRate && (float) $configuredRate > 0) {
                return (float) $configuredRate;
            }
        } catch (\Throwable $e) {}

        // 3. Static fallback rates
        return self::FALLBACK_RATES[$code] ?? 1.0;
    }

    /**
     * Convert an amount between any two currencies keeping exact precision (default 2 decimal places).
     */
    public static function convertExact(float $amount, string $fromCurrency, string $toCurrency, int $precision = 2): float
    {
        $from = static::normalizeCurrencyCode($fromCurrency);
        $to = static::normalizeCurrencyCode($toCurrency);

        if ($from === $to) {
            return round($amount, $precision);
        }

        $rateFrom = ($from === 'USD') ? 1.0 : static::getExchangeRate($from);
        $rateTo = ($to === 'USD') ? 1.0 : static::getExchangeRate($to);
        if ($rateFrom <= 0) {
            $rateFrom = 1.0;
        }
        $usd = $amount / $rateFrom;
        return round($usd * $rateTo, $precision);
    }

    /**
     * Convert an amount from USD to target currency.
     */
    public static function convertFromUsd(float $usdAmount, string $targetCurrency): float
    {
        $rate = static::getExchangeRate($targetCurrency);
        $converted = $usdAmount * $rate;

        return round($converted, 0);
    }

    /**
     * Convert an amount from source currency to USD.
     */
    public static function convertToUsd(float $amount, string $sourceCurrency, int $precision = 2): float
    {
        return static::convertExact($amount, $sourceCurrency, 'USD', $precision);
    }

    /**
     * Convert an amount between any two currencies.
     */
    public static function convert(float $amount, string $fromCurrency, string $toCurrency): float
    {
        return round(static::convertExact($amount, $fromCurrency, $toCurrency, 4), 0);
    }

    /**
     * Format a price with currency symbol and precision (rounded to nearest whole number).
     */
    public static function format(float $amount, string $currencyCode, ?string $symbol = null): string
    {
        $sym = $symbol ?: CountryService::getCurrencySymbolByCode($currencyCode);

        return $sym . number_format(round($amount, 0), 0);
    }
}
