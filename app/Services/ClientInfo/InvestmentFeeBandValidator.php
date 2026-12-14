<?php

namespace App\Services\ClientInfo;

use App\Support\Decimal;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class InvestmentFeeBandValidator
{
    public const BAND_TYPES = [
        'investment_slab',
        'process_fee',
        'consultancy_fee',
    ];

    /**
     * Validate and normalize submitted fee bands, preventing inverted or overlapping investment slabs.
     *
     * @param  array<int, array<string, mixed>>  $bands
     * @return list<array<string, mixed>>
     */
    public function validateAndNormalize(array $bands): array
    {
        $normalized = [];
        $slabs = [];

        foreach (array_values($bands) as $index => $band) {
            $type = trim((string) ($band['band_type'] ?? ''));
            $label = trim((string) ($band['label'] ?? ''));
            $termLabel = trim((string) ($band['term_label'] ?? ''));

            if (! in_array($type, self::BAND_TYPES, true)) {
                throw ValidationException::withMessages([
                    "fee_bands.{$index}.band_type" => 'Invalid fee band type.',
                ]);
            }

            if ($label === '') {
                throw ValidationException::withMessages([
                    "fee_bands.{$index}.label" => 'Fee item label is required.',
                ]);
            }

            try {
                $amount = Decimal::normalize((string) ($band['amount'] ?? ''));
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages([
                    "fee_bands.{$index}.amount" => 'Enter a valid non-negative amount with up to 2 decimal places.',
                ]);
            }

            $minRaw = $band['min_investment_lakhs'] ?? null;
            $maxRaw = $band['max_investment_lakhs'] ?? null;
            $minInclusive = filter_var($band['min_inclusive'] ?? false, FILTER_VALIDATE_BOOL);
            $maxInclusive = filter_var($band['max_inclusive'] ?? true, FILTER_VALIDATE_BOOL);

            $min = null;
            $max = null;

            if ($type === 'investment_slab') {
                if ($minRaw === null || trim((string) $minRaw) === '') {
                    throw ValidationException::withMessages([
                        "fee_bands.{$index}.min_investment_lakhs" => 'Minimum investment (in Lakhs) is required for an investment slab.',
                    ]);
                }

                try {
                    $min = Decimal::normalize((string) $minRaw);
                } catch (InvalidArgumentException) {
                    throw ValidationException::withMessages([
                        "fee_bands.{$index}.min_investment_lakhs" => 'Minimum investment must be a valid non-negative decimal.',
                    ]);
                }

                if ($maxRaw !== null && trim((string) $maxRaw) !== '') {
                    try {
                        $max = Decimal::normalize((string) $maxRaw);
                    } catch (InvalidArgumentException) {
                        throw ValidationException::withMessages([
                            "fee_bands.{$index}.max_investment_lakhs" => 'Maximum investment must be a valid non-negative decimal.',
                        ]);
                    }

                    $comparison = Decimal::comp($min, $max);
                    $validBound = ($minInclusive && $maxInclusive) ? $comparison <= 0 : $comparison === -1;

                    if (! $validBound) {
                        throw ValidationException::withMessages([
                            "fee_bands.{$index}.max_investment_lakhs" => 'Maximum investment must exceed minimum investment for the chosen inclusivity bounds.',
                        ]);
                    }
                }

                $slabs[] = [
                    'index' => $index,
                    'label' => $label,
                    'min' => $min,
                    'min_inclusive' => $minInclusive,
                    'max' => $max,
                    'max_inclusive' => $maxInclusive,
                ];
            }

            $normalized[] = [
                'band_type' => $type,
                'label' => $label,
                'min_investment_lakhs' => $min,
                'min_inclusive' => $type === 'investment_slab' ? $minInclusive : false,
                'max_investment_lakhs' => $max,
                'max_inclusive' => $type === 'investment_slab' ? $maxInclusive : true,
                'term_label' => $termLabel !== '' ? $termLabel : null,
                'amount' => $amount,
                'display_order' => (int) ($band['display_order'] ?? ($index + 1)),
            ];
        }

        $this->assertNoOverlaps($slabs);

        return $normalized;
    }

    /**
     * Resolve applicable slab amount cleanly without inventing fees on gaps or missing investment.
     *
     * @param  array<int, array<string, mixed>>  $bands
     * @return array{status: string, matched_band: ?array<string, mixed>, amount: ?string}
     */
    public function resolveForInvestment(array $bands, mixed $capitalInvestmentLakhs): array
    {
        $investmentRaw = $capitalInvestmentLakhs !== null ? trim((string) $capitalInvestmentLakhs) : '';
        if ($investmentRaw === '') {
            return ['status' => 'investment_missing', 'matched_band' => null, 'amount' => null];
        }

        try {
            $investment = Decimal::normalize($investmentRaw);
        } catch (InvalidArgumentException) {
            return ['status' => 'investment_invalid', 'matched_band' => null, 'amount' => null];
        }

        $slabs = array_values(array_filter(
            $bands,
            fn (array $band): bool => ($band['band_type'] ?? '') === 'investment_slab'
        ));

        if ($slabs === []) {
            return ['status' => 'no_slabs_configured', 'matched_band' => null, 'amount' => null];
        }

        $matches = [];

        foreach ($slabs as $slab) {
            if (! isset($slab['min_investment_lakhs']) || $slab['min_investment_lakhs'] === null) {
                continue;
            }

            $min = Decimal::normalize((string) $slab['min_investment_lakhs']);
            $minInc = (bool) ($slab['min_inclusive'] ?? false);
            $minCmp = Decimal::comp($investment, $min);
            $passesMin = $minInc ? $minCmp >= 0 : $minCmp === 1;

            if (! $passesMin) {
                continue;
            }

            $maxRaw = $slab['max_investment_lakhs'] ?? null;
            if ($maxRaw !== null && trim((string) $maxRaw) !== '') {
                $max = Decimal::normalize((string) $maxRaw);
                $maxInc = (bool) ($slab['max_inclusive'] ?? true);
                $maxCmp = Decimal::comp($investment, $max);
                $passesMax = $maxInc ? $maxCmp <= 0 : $maxCmp === -1;

                if (! $passesMax) {
                    continue;
                }
            }

            $matches[] = $slab;
        }

        if (count($matches) === 1) {
            return [
                'status' => 'matched',
                'matched_band' => $matches[0],
                'amount' => Decimal::normalize((string) $matches[0]['amount']),
            ];
        }

        if (count($matches) > 1) {
            return ['status' => 'ambiguous', 'matched_band' => null, 'amount' => null];
        }

        return ['status' => 'gap_unconfigured', 'matched_band' => null, 'amount' => null];
    }

    /**
     * @param  list<array{index: int, label: string, min: string, min_inclusive: bool, max: ?string, max_inclusive: bool}>  $slabs
     */
    private function assertNoOverlaps(array $slabs): void
    {
        $count = count($slabs);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if ($this->intervalsOverlap($slabs[$i], $slabs[$j])) {
                    throw ValidationException::withMessages([
                        "fee_bands.{$slabs[$j]['index']}.min_investment_lakhs" => sprintf(
                            'Investment slab "%s" overlaps with "%s".',
                            $slabs[$j]['label'],
                            $slabs[$i]['label'],
                        ),
                    ]);
                }
            }
        }
    }

    /**
     * @param  array{min: string, min_inclusive: bool, max: ?string, max_inclusive: bool}  $a
     * @param  array{min: string, min_inclusive: bool, max: ?string, max_inclusive: bool}  $b
     */
    private function intervalsOverlap(array $a, array $b): bool
    {
        $aStrictlyBelowB = $a['max'] !== null && (
            Decimal::comp($a['max'], $b['min']) === -1
            || (Decimal::comp($a['max'], $b['min']) === 0 && ! ($a['max_inclusive'] && $b['min_inclusive']))
        );

        $bStrictlyBelowA = $b['max'] !== null && (
            Decimal::comp($b['max'], $a['min']) === -1
            || (Decimal::comp($b['max'], $a['min']) === 0 && ! ($b['max_inclusive'] && $a['min_inclusive']))
        );

        return ! ($aStrictlyBelowB || $bStrictlyBelowA);
    }
}
