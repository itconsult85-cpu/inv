<?php

namespace App\Libraries;

/**
 * Ringkasan FSCM untuk dashboard.
 *
 * Semua query di kelas ini bersifat read-only. Pengelompokan surat jalan
 * memakai source_no invoice_out_detail agar partial billing tetap terlihat
 * sebagai nilai sudah ditagihkan dan sisa yang belum ditagihkan.
 */
class DashboardFscmSummary
{
    public static function build($db, array $period, ?array $duePeriod = null): array
    {
        $summary = [
            'surat_jalan_belum' => 0,
            'nilai_belum' => 0.0,
            'surat_jalan_sudah' => 0,
            'nilai_sudah' => 0.0,
            'surat_jalan_total' => 0,
            'nilai_total' => 0.0,
            'due_dates' => [],
        ];

        if (!$db->tableExists('detail_barangkeluar') || !$db->tableExists('barangkeluar')
            || !$db->tableExists('invoice_out') || !$db->tableExists('invoice_out_detail')) {
            return $summary;
        }

        $shipmentRows = $db->query(
            "SELECT
                dk.detfaktur AS source_no,
                bk.tglfaktur,
                MAX(p.pelnama) AS customer_name,
                dk.detbrgkode AS product_code,
                SUM(dk.detjml) AS qty_shipped,
                COALESCE(MAX(b.harga), MAX(dp.unit_price), 0) AS unit_price
             FROM detail_barangkeluar dk
             LEFT JOIN barangkeluar bk ON bk.faktur = dk.detfaktur
             LEFT JOIN pelanggan p ON p.pelid = dk.detidpel
             LEFT JOIN barang b ON b.brgkode = dk.detbrgkode
             LEFT JOIN (
                 SELECT detnopo, detkodebrg,
                        MAX(detharga / NULLIF(detqty, 0)) AS unit_price
                 FROM detail_po
                 GROUP BY detnopo, detkodebrg
             ) dp ON dp.detnopo = dk.detpo AND dp.detkodebrg = dk.detbrgkode
             WHERE COALESCE(bk.tglfaktur, '1970-01-01') >= ?
               AND COALESCE(bk.tglfaktur, '2099-12-31') <= ?
               AND (
                    UPPER(COALESCE(dk.detfaktur, '')) LIKE '%FSCM%'
                    OR UPPER(COALESCE(p.pelnama, '')) LIKE '%FSCM%'
               )
             GROUP BY dk.detfaktur, bk.tglfaktur, dk.detbrgkode
             ORDER BY bk.tglfaktur DESC, dk.detfaktur ASC",
            [$period['start_date'], $period['end_date']]
        )->getResultArray();

        $invoiceRows = $db->query(
            "SELECT iod.source_no, iod.product_code,
                    SUM(iod.qty) AS qty_invoiced,
                    SUM(COALESCE(iod.amount, 0)) AS amount_invoiced
             FROM invoice_out_detail iod
             INNER JOIN invoice_out io ON io.id = iod.invoice_id
             WHERE io.status = 'AKTIF'
             GROUP BY iod.source_no, iod.product_code"
        )->getResultArray();

        $invoicesByLine = [];
        foreach ($invoiceRows as $row) {
            $key = (string) ($row['source_no'] ?? '') . '|' . (string) ($row['product_code'] ?? '');
            $invoicesByLine[$key] = [
                'qty' => (float) ($row['qty_invoiced'] ?? 0),
                'amount' => (float) ($row['amount_invoiced'] ?? 0),
            ];
        }

        $shipments = [];
        foreach ($shipmentRows as $row) {
            $sourceNo = (string) ($row['source_no'] ?? '');
            $productCode = (string) ($row['product_code'] ?? '');
            $lineInvoice = $invoicesByLine[$sourceNo . '|' . $productCode] ?? ['qty' => 0.0, 'amount' => 0.0];
            $qtyShipped = max((float) ($row['qty_shipped'] ?? 0), 0);
            $qtyInvoiced = min(max((float) $lineInvoice['qty'], 0), $qtyShipped);
            $unitPrice = max((float) ($row['unit_price'] ?? 0), 0);
            $key = $sourceNo;

            if (!isset($shipments[$key])) {
                $shipments[$key] = [
                    'qty_shipped' => 0.0,
                    'qty_invoiced' => 0.0,
                    'value_shipped' => 0.0,
                    'value_invoiced' => 0.0,
                ];
            }
            $shipments[$key]['qty_shipped'] += $qtyShipped;
            $shipments[$key]['qty_invoiced'] += $qtyInvoiced;
            $shipments[$key]['value_shipped'] += $qtyShipped * $unitPrice;
            // Nominal sudah ditagihkan memakai amount invoice aktual, karena
            // harga invoice dapat berbeda dari harga master produk.
            $shipments[$key]['value_invoiced'] += max((float) $lineInvoice['amount'], 0);
        }

        foreach ($shipments as $shipment) {
            $remainingQty = max($shipment['qty_shipped'] - $shipment['qty_invoiced'], 0);
            $remainingValue = max($shipment['value_shipped'] - $shipment['value_invoiced'], 0);
            $hasBilled = $shipment['qty_invoiced'] > 0.0001;
            $hasRemaining = $remainingQty > 0.0001;

            if ($hasBilled) {
                $summary['surat_jalan_sudah']++;
                $summary['nilai_sudah'] += $shipment['value_invoiced'];
            }
            if ($hasRemaining) {
                $summary['surat_jalan_belum']++;
                $summary['nilai_belum'] += $remainingValue;
            }
        }

        $summary['surat_jalan_total'] = count($shipments);
        $summary['nilai_total'] = $summary['nilai_belum'] + $summary['nilai_sudah'];

        $invoiceRows = $db->query(
            "SELECT io.invoice_date, io.grand_total, COALESCE(io.paid_total, 0) AS paid_total,
                        CASE
                            WHEN ROUND(COALESCE(io.paid_total, 0)) <= 0 THEN 'Belum Lunas'
                            WHEN ROUND(COALESCE(io.paid_total, 0)) >= ROUND(io.grand_total) THEN 'Lunas'
                            ELSE 'Dibayar Sebagian'
                        END AS payment_status
             FROM invoice_out io
             WHERE io.status = 'AKTIF'
               AND (
                    UPPER(COALESCE(io.customer_name, '')) LIKE '%FSCM%'
                    OR EXISTS (
                        SELECT 1 FROM invoice_out_detail iod
                        WHERE iod.invoice_id = io.id
                          AND UPPER(COALESCE(iod.source_no, '')) LIKE '%FSCM%'
                    )
               )
             ORDER BY io.invoice_date ASC, io.id ASC"
        )->getResultArray();

        if ($duePeriod !== null) {
            $monthCursor = (new \DateTimeImmutable($duePeriod['start_date']))->modify('first day of this month');
            $lastMonth = (new \DateTimeImmutable($duePeriod['end_date']))->modify('first day of this month');
            while ($monthCursor <= $lastMonth) {
                foreach ([15, 25] as $dueDay) {
                    $dueDate = $monthCursor->format('Y-m-') . str_pad((string) $dueDay, 2, '0', STR_PAD_LEFT);
                    $summary['due_dates'][$dueDate] = [
                        'due_date' => $dueDate,
                        'invoice_count' => 0,
                        'amount' => 0.0,
                        'chart_amount' => 0.0,
                        'statuses' => [],
                        'month' => substr($dueDate, 0, 7),
                    ];
                }
                $monthCursor = $monthCursor->modify('+1 month');
            }
        }

        foreach ($invoiceRows as $invoice) {
            $invoiceDate = (string) ($invoice['invoice_date'] ?? '');
            $timestamp = strtotime($invoiceDate);
            if (!$timestamp) {
                continue;
            }
            // Kebijakan FSCM: invoice tanggal 1-15 jatuh tempo tanggal 15
            // bulan berikutnya; invoice tanggal 16-akhir bulan jatuh tempo
            // tanggal 25 bulan berikutnya.
            $dueDay = (int) date('j', $timestamp) <= 15 ? 15 : 25;
            $nextMonth = (new \DateTimeImmutable($invoiceDate))->modify('first day of next month');
            $dueDate = $nextMonth->format('Y-m-') . str_pad((string) $dueDay, 2, '0', STR_PAD_LEFT);
            if ($duePeriod !== null
                && ($dueDate < ($duePeriod['start_date'] ?? '0000-00-00')
                    || $dueDate > ($duePeriod['end_date'] ?? '9999-12-31'))) {
                continue;
            }
            if (!isset($summary['due_dates'][$dueDate])) {
                $summary['due_dates'][$dueDate] = [
                    'due_date' => $dueDate,
                    'invoice_count' => 0,
                    'amount' => 0.0,
                    'chart_amount' => 0.0,
                    'statuses' => [],
                    'month' => substr($dueDate, 0, 7),
                ];
            }
            $summary['due_dates'][$dueDate]['invoice_count']++;
            $remainingAmount = InvoiceRupiah::remaining(
                $invoice['grand_total'],
                $invoice['paid_total']
            );
            $summary['due_dates'][$dueDate]['amount'] += $remainingAmount;
            // Grafik menunjukkan total invoice jatuh tempo, termasuk invoice lunas.
            // Kolom tabel amount tetap menunjukkan sisa tagihan.
            $summary['due_dates'][$dueDate]['chart_amount'] += InvoiceRupiah::normalize($invoice['grand_total']);
            $paymentStatus = (string) ($invoice['payment_status'] ?? 'Belum Lunas');
            $summary['due_dates'][$dueDate]['statuses'][$paymentStatus] =
                ($summary['due_dates'][$dueDate]['statuses'][$paymentStatus] ?? 0) + 1;
        }

        $summary['due_dates'] = array_values($summary['due_dates']);
        usort($summary['due_dates'], static fn(array $a, array $b): int => strcmp($a['due_date'], $b['due_date']));

        // ============================================================
        // Tagihan Keluar (Invoice Out FSCM) - detail invoice & surat jalan
        // ============================================================
        $invoiceOutDetailRows = $db->query(
            "SELECT io.id, io.invoice_no, io.invoice_date, io.customer_name, io.grand_total,
                    COALESCE(io.paid_total, 0) AS paid_total,
                    GROUP_CONCAT(DISTINCT iod.source_no ORDER BY iod.source_no SEPARATOR ', ') AS surat_jalan_list
             FROM invoice_out io
             LEFT JOIN invoice_out_detail iod ON iod.invoice_id = io.id
             WHERE io.status = 'AKTIF'
               AND (
                    UPPER(COALESCE(io.customer_name, '')) LIKE '%FSCM%'
                    OR EXISTS (
                        SELECT 1 FROM invoice_out_detail iod2
                        WHERE iod2.invoice_id = io.id
                          AND UPPER(COALESCE(iod2.source_no, '')) LIKE '%FSCM%'
                    )
               )
             GROUP BY io.id, io.invoice_no, io.invoice_date, io.customer_name, io.grand_total, io.paid_total
             ORDER BY io.invoice_date DESC, io.id DESC"
        )->getResultArray();

        $keluarByMonth = [];
        foreach ($invoiceOutDetailRows as $inv) {
            $invDate = (string) ($inv['invoice_date'] ?? '');
            $ts = strtotime($invDate);
            if (!$ts) {
                continue;
            }
            $dueDay = (int) date('j', $ts) <= 15 ? 15 : 25;
            $nextMonth = (new \DateTimeImmutable($invDate))->modify('first day of next month');
            $dueDate = $nextMonth->format('Y-m-') . str_pad((string) $dueDay, 2, '0', STR_PAD_LEFT);
            if ($duePeriod !== null
                && ($dueDate < ($duePeriod['start_date'] ?? '0000-00-00')
                    || $dueDate > ($duePeriod['end_date'] ?? '9999-12-31'))) {
                continue;
            }
            $monthKey = substr($dueDate, 0, 7);
            $grandTotal = InvoiceRupiah::normalize($inv['grand_total']);
            $remaining = InvoiceRupiah::remaining($inv['grand_total'], $inv['paid_total']);
            $keluarByMonth[$monthKey] = ($keluarByMonth[$monthKey] ?? 0.0) + $grandTotal;

            $summary['tagihan_keluar'][] = [
                'invoice_no' => (string) ($inv['invoice_no'] ?? '-'),
                'invoice_date' => $invDate,
                'due_date' => $dueDate,
                'due_month' => $monthKey,
                'customer_name' => (string) ($inv['customer_name'] ?? '-'),
                'surat_jalan' => (string) ($inv['surat_jalan_list'] ?? '-'),
                'grand_total' => $grandTotal,
                'remaining' => $remaining,
            ];
        }

        // ============================================================
        // Tagihan Masuk (Invoice In) - per bulan (yang sudah due date)
        // ============================================================
        $masukByMonth = [];
        if ($db->tableExists('invoice_in')) {
            $hasDueDateCol = $db->fieldExists('due_date', 'invoice_in');
            $hasPaidTotalCol = $db->fieldExists('paid_total', 'invoice_in');
            $dueSelect = $hasDueDateCol ? 'ii.due_date' : 'ii.invoice_date AS due_date';
            $paidSelect = $hasPaidTotalCol ? 'COALESCE(ii.paid_total, 0) AS paid_total' : '0 AS paid_total';
            $invoiceInRows = $db->query(
                "SELECT ii.id, ii.invoice_no, ii.invoice_date, {$dueSelect},
                        COALESCE(ii.supplier_name, '-') AS supplier_name,
                        ii.grand_total, {$paidSelect}
                 FROM invoice_in ii
                 WHERE ii.status = 'AKTIF'
                 ORDER BY ii.invoice_date DESC, ii.id DESC"
            )->getResultArray();

            $today = date('Y-m-d');
            foreach ($invoiceInRows as $inv) {
                $dueDate = (string) ($inv['due_date'] ?? $inv['invoice_date'] ?? '');
                if ($dueDate === '') {
                    continue;
                }
                if ($dueDate > $today) {
                    continue; // hanya yang sudah due date
                }
                if ($duePeriod !== null
                    && ($dueDate < ($duePeriod['start_date'] ?? '0000-00-00')
                        || $dueDate > ($duePeriod['end_date'] ?? '9999-12-31'))) {
                    continue;
                }
                $monthKey = substr($dueDate, 0, 7);
                $grandTotal = InvoiceRupiah::normalize($inv['grand_total']);
                $remaining = InvoiceRupiah::remaining($inv['grand_total'], $inv['paid_total']);
                $masukByMonth[$monthKey] = ($masukByMonth[$monthKey] ?? 0.0) + $grandTotal;

                $summary['tagihan_masuk'][] = [
                    'invoice_no' => (string) ($inv['invoice_no'] ?? '-'),
                    'invoice_date' => (string) ($inv['invoice_date'] ?? ''),
                    'due_date' => $dueDate,
                    'due_month' => $monthKey,
                    'supplier_name' => (string) ($inv['supplier_name'] ?? '-'),
                    'grand_total' => $grandTotal,
                    'remaining' => $remaining,
                ];
            }
        }

        // ============================================================
        // Grafik Bulanan (Sumbu X: Tanggal 15 & 25, 2 Line: Tagihan Keluar vs Tagihan Masuk)
        // ============================================================
        $keluar15 = 0.0;
        $keluar25 = 0.0;
        foreach (($summary['tagihan_keluar'] ?? []) as $tk) {
            $day = (int) date('j', strtotime((string) ($tk['due_date'] ?? '')));
            if ($day <= 15) {
                $keluar15 += (float) ($tk['grand_total'] ?? 0);
            } else {
                $keluar25 += (float) ($tk['grand_total'] ?? 0);
            }
        }

        $masuk15 = 0.0;
        $masuk25 = 0.0;
        foreach (($summary['tagihan_masuk'] ?? []) as $tm) {
            $day = (int) date('j', strtotime((string) ($tm['due_date'] ?? '')));
            if ($day <= 15) {
                $masuk15 += (float) ($tm['grand_total'] ?? 0);
            } else {
                $masuk25 += (float) ($tm['grand_total'] ?? 0);
            }
        }

        $monthLabel = $duePeriod !== null && !empty($duePeriod['month'])
            ? date('M Y', strtotime($duePeriod['month'] . '-01'))
            : date('M Y');

        $summary['monthly_chart'] = [
            [
                'month' => $duePeriod['month'] ?? date('Y-m'),
                'label' => '15 ' . $monthLabel,
                'tagihan_keluar' => $keluar15,
                'tagihan_masuk' => $masuk15,
            ],
            [
                'month' => $duePeriod['month'] ?? date('Y-m'),
                'label' => '25 ' . $monthLabel,
                'tagihan_keluar' => $keluar25,
                'tagihan_masuk' => $masuk25,
            ],
        ];

        // ============================================================
        // Tagihan Bermasalah (dari BTB Bermasalah di rencana_pengiriman)
        // ============================================================
        if ($db->tableExists('rencana_pengiriman') && $db->fieldExists('btb_status', 'rencana_pengiriman')) {
            $bermasalahRows = $db->query(
                "SELECT rp.no_do,
                        MAX(rp.no_btb) AS no_btb,
                        MAX(COALESCE(NULLIF(rp.btb_status, ''), 'belum_keluar')) AS btb_status,
                        MAX(rp.btb_catatan) AS btb_catatan,
                        COUNT(DISTINCT rp.id) AS item_count,
                        SUM(rp.qty * COALESCE(b.harga, dp.unit_price, 0)) AS total_nilai
                 FROM rencana_pengiriman rp
                 LEFT JOIN barang b ON b.brgkode = rp.kode_produk
                 LEFT JOIN (
                     SELECT detnopo, detkodebrg,
                            MAX(detharga / NULLIF(detqty, 0)) AS unit_price
                     FROM detail_po
                     GROUP BY detnopo, detkodebrg
                 ) dp ON dp.detnopo = rp.no_po AND dp.detkodebrg = rp.kode_produk
                 WHERE rp.status = 1
                 GROUP BY rp.no_do
                 ORDER BY FIELD(MAX(COALESCE(NULLIF(rp.btb_status, ''), 'belum_keluar')), 'bermasalah', 'belum_keluar', 'completed'), rp.no_do DESC"
            )->getResultArray();

            foreach ($bermasalahRows as $row) {
                $summary['tagihan_bermasalah'][] = [
                    'no_do' => (string) ($row['no_do'] ?? '-'),
                    'no_btb' => (string) ($row['no_btb'] ?? '-'),
                    'btb_status' => (string) ($row['btb_status'] ?? 'belum_keluar'),
                    'catatan' => (string) ($row['btb_catatan'] ?? ''),
                    'item_count' => (int) ($row['item_count'] ?? 0),
                    'total_nilai' => (float) ($row['total_nilai'] ?? 0),
                ];
            }
        }

        return $summary;
    }
}
