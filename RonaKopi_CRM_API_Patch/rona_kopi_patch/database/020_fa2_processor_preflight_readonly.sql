-- RonaKopi FA2 SO/PO Processor preflight
-- READ ONLY: this script does not INSERT, UPDATE, DELETE, ALTER, or CREATE anything.
USE `db_erp_rona`;

-- 1) Confirm database and storage engines. All participating tables should be InnoDB.
SELECT DATABASE() AS active_database;
SELECT TABLE_NAME, ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'fa2_requests','fa2_decisions','fa2_snapshots','fa2_events',
    'fa2_transaction_staging','fa2_transaction_execution_log',
    'sales_orders','sales_order_lines','purchase_orders',
    'inventory_stock','stock_moves','audit_trail','contacts',
    'products','warehouses','users'
  )
ORDER BY TABLE_NAME;

-- 2) Confirm columns required by the processor.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND (
    (TABLE_NAME='fa2_transaction_staging' AND COLUMN_NAME IN (
      'request_id','transaction_type','idempotency_key','payload_json',
      'payload_sha256','processing_status','automatic_attempt_count',
      'manual_attempt_count','created_by','result_document_no','processed_at',
      'last_error_code','last_error_message','resolved_by','resolved_at','resolution_notes'
    )) OR
    (TABLE_NAME='fa2_transaction_execution_log' AND COLUMN_NAME IN (
      'staging_id','attempt_no','execution_status','payload_sha256',
      'document_no','error_code','error_message','started_at','finished_at'
    )) OR
    (TABLE_NAME='sales_orders' AND COLUMN_NAME IN (
      'id','customer_id','warehouse_code','total_amount','tax_amount',
      'gross_amount','status','actor_id','confirmed_at','created_at'
    )) OR
    (TABLE_NAME='sales_order_lines' AND COLUMN_NAME IN (
      'so_id','sku','qty','qty_delivered','qty_returned','unit_price',
      'discount_pct','subtotal','below_cost_approved','created_at'
    )) OR
    (TABLE_NAME='purchase_orders' AND COLUMN_NAME IN (
      'id','vendor_id','sku','warehouse_code','qty_ordered','unit_price',
      'status','actor_id','confirmed_at'
    )) OR
    (TABLE_NAME='stock_moves' AND COLUMN_NAME IN (
      'move_type','sku','warehouse_code','quantity','unit_cost',
      'source_document','idempotency_key','description','actor_id','created_at'
    )) OR
    (TABLE_NAME='audit_trail' AND COLUMN_NAME IN (
      'table_name','record_id','action','new_state','changed_fields',
      'actor_id','source_document','created_at'
    ))
  )
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- 3) Confirm document-number function exists.
SELECT ROUTINE_NAME, ROUTINE_TYPE, DATA_TYPE
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE()
  AND ROUTINE_NAME = 'next_doc_number';

-- 4) Confirm staging unique keys and stock movement idempotency key.
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND ((TABLE_NAME='fa2_transaction_staging' AND INDEX_NAME IN (
          'uq_fa2_stage_request','uq_fa2_stage_idempotency'
       )) OR (TABLE_NAME='stock_moves' AND INDEX_NAME='uq_stock_moves_idem'))
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- 5) Confirm append-only execution-log triggers and staging payload protection.
SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
  AND TRIGGER_NAME LIKE 'trg_fa2_%'
ORDER BY EVENT_OBJECT_TABLE, TRIGGER_NAME;
