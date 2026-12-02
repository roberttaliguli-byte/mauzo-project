<?php

namespace App\Services;

use App\Models\Bidhaa;
use App\Models\Manunuzi;
use Illuminate\Support\Str;

/**
 * Records the purchase (manunuzi) side of products that are entered directly
 * into the product register, so all costs show up in the manunuzi register.
 *
 * Manual entry  -> one manunuzi row for that product.
 * Excel upload  -> ONE manunuzi row for the whole upload, with every product
 *                  kept in the new_bidhaa JSON snapshot.
 *
 * These rows are for cost tracking only. Stock is never changed here: the
 * product entry path has already set/incremented the stock itself.
 */
class ProductPurchaseRecorder
{
    /**
     * Record a manunuzi for a product that is being entered for the first time.
     */
    public function recordForNewProduct(Bidhaa $bidhaa, ?int $createdBy = null): ?Manunuzi
    {
        $idadi = round((float) $bidhaa->idadi, 2);
        $unitCost = round((float) $bidhaa->bei_nunua, 2);

        $data = [
            'company_id'     => $bidhaa->company_id,
            'bidhaa_id'      => $bidhaa->id,
            'idadi'          => $idadi,
            'bei'            => round($idadi * $unitCost, 2),
            'unit_cost'      => $unitCost,
            'expiry'         => $bidhaa->expiry,
            'chanzo'         => 'mengineyo',
            'mengineyo'      => 'Bidhaa mpya iliyoingizwa kwenye mfumo (manunuzi ya moja kwa moja)',
            'hali_ya_malipo' => 'imekamilika',
            'status'         => 'final',
            'is_auto_generated' => true,
        ];

        if ($createdBy) {
            $data['created_by'] = $createdBy;
        }

        return Manunuzi::create($data);
    }

    /**
     * Record an entire Excel upload as a SINGLE manunuzi row.
     *
     * Each line must contain: bidhaa_id, jina, aina, kipimo, idadi
     * (the purchased quantity), bei_nunua, bei_kuuza, expiry and hali
     * ('mpya' for a newly created product, 'iliyopo' for a stock increase).
     *
     * @param array<int, array<string, mixed>> $lines
     */
    public function recordExcelImport(array $lines, int $companyId, ?int $createdBy = null): ?Manunuzi
    {
        if (empty($lines)) {
            return null;
        }

        $snapshot = [];
        $totalQty = 0.0;
        $totalCost = 0.0;

        foreach ($lines as $line) {
            $qty = round((float) ($line['idadi'] ?? 0), 2);
            $unitCost = round((float) ($line['bei_nunua'] ?? 0), 2);
            $cost = round($qty * $unitCost, 2);

            $totalQty += $qty;
            $totalCost += $cost;

            $expiry = $line['expiry'] ?? null;
            if ($expiry instanceof \DateTimeInterface) {
                $expiry = $expiry->format('Y-m-d');
            }

            $snapshot[] = [
                'bidhaa_id' => $line['bidhaa_id'] ?? null,
                'jina'      => $line['jina'] ?? '',
                'aina'      => $line['aina'] ?? null,
                'kipimo'    => $line['kipimo'] ?? null,
                'idadi'     => $qty,
                'bei_nunua' => $unitCost,
                'gharama'   => $cost,
                'bei_kuuza' => isset($line['bei_kuuza']) ? round((float) $line['bei_kuuza'], 2) : null,
                'expiry'    => $expiry ?: null,
                'hali'      => $line['hali'] ?? 'mpya',
            ];
        }

        $totalQty = round($totalQty, 2);
        $totalCost = round($totalCost, 2);

        $data = [
            'company_id'     => $companyId,
            'bidhaa_id'      => null,
            'batch_id'       => 'EXCEL-' . now()->format('Ymd') . '-' . strtoupper(Str::random(4)),
            'new_bidhaa'     => $snapshot,
            'idadi'          => $totalQty,
            'bei'            => $totalCost,
            'unit_cost'      => $totalQty > 0 ? round($totalCost / $totalQty, 2) : 0,
            'chanzo'         => 'mengineyo',
            'mengineyo'      => 'Upakiaji wa Excel: ' . count($snapshot) . ' bidhaa kwenye manunuzi moja',
            'hali_ya_malipo' => 'imekamilika',
            'status'         => 'final',
            'is_auto_generated' => true,
        ];

        if ($createdBy) {
            $data['created_by'] = $createdBy;
        }

        return Manunuzi::create($data);
    }
}
