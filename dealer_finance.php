<?php

function dealer_settlement_invoice_source_sql(): string {
    $hasInvoiceKind = column_exists('dealer_invoices', 'invoice_kind');
    $legacyKindFilter = $hasInvoiceKind ? "legacy.invoice_kind = 'legacy'" : '1=1';
    $portalKindFilter = $hasInvoiceKind ? "invoice_kind = 'portal'" : "invoice_number NOT LIKE 'DIM-%'";
    $manualPeriodKindFilter = $hasInvoiceKind ? "invoice_kind = 'manual_period'" : "invoice_number LIKE 'DIM-%'";

    // Keep reports and settlements on the same deduplicated invoice source.
    return "(
        SELECT legacy.id, legacy.invoice_number, legacy.dealer_id, legacy.invoice_date,
               legacy.dealer_name_snapshot, legacy.dealer_code_snapshot, legacy.grand_total,
               legacy.currency_snapshot, 'legacy' AS invoice_type
        FROM dealer_invoices legacy
        WHERE legacy.billing_period IS NULL AND {$legacyKindFilter} AND NOT EXISTS (
            SELECT 1 FROM dealer_invoice_ledgers dl
            WHERE dl.dealer_id = legacy.dealer_id
              AND NOT EXISTS (
                  SELECT 1
                  FROM dealer_invoice_items li
                  WHERE li.invoice_id = legacy.id
                    AND (
                        SELECT COUNT(*)
                        FROM dealer_invoice_items li2
                        WHERE li2.invoice_id = legacy.id
                          AND li2.package_id <=> li.package_id
                          AND li2.package_name_snapshot = li.package_name_snapshot
                          AND li2.quantity = li.quantity
                          AND li2.wholesale_rate_snapshot = li.wholesale_rate_snapshot
                          AND li2.package_total_snapshot = li.package_total_snapshot
                    ) > (
                        SELECT COUNT(*)
                        FROM dealer_invoice_ledger_items lli
                        WHERE lli.ledger_id = dl.id
                          AND lli.purchase_date = legacy.invoice_date
                          AND lli.package_id <=> li.package_id
                          AND lli.package_name_snapshot = li.package_name_snapshot
                          AND lli.quantity = li.quantity
                          AND lli.wholesale_rate_snapshot = li.wholesale_rate_snapshot
                          AND lli.package_total_snapshot = li.package_total_snapshot
                    )
              )
        ) AND (
            legacy.invoice_number LIKE 'DMS-%'
            OR NOT EXISTS (
                SELECT 1 FROM dealer_invoices newer
                WHERE newer.dealer_id = legacy.dealer_id AND newer.invoice_date = legacy.invoice_date
                  AND newer.total_quantity = legacy.total_quantity AND newer.grand_total = legacy.grand_total
                  AND (newer.created_at > legacy.created_at OR (newer.created_at = legacy.created_at AND newer.id > legacy.id))
            )
        )
        UNION ALL
        SELECT id, invoice_number, dealer_id, invoice_date, dealer_name_snapshot,
               dealer_code_snapshot, grand_total, currency_snapshot, 'ledger' AS invoice_type
        FROM dealer_invoice_ledgers
        UNION ALL
        SELECT id, invoice_number, dealer_id, invoice_date, dealer_name_snapshot,
               dealer_code_snapshot, grand_total, currency_snapshot, 'portal' AS invoice_type
        FROM dealer_invoices WHERE billing_period IS NOT NULL AND {$portalKindFilter}
        UNION ALL
        SELECT id, invoice_number, dealer_id, invoice_date, dealer_name_snapshot,
               dealer_code_snapshot, grand_total, currency_snapshot, 'manual_period' AS invoice_type
        FROM dealer_invoices WHERE billing_period IS NOT NULL AND {$manualPeriodKindFilter}
    )";
}
