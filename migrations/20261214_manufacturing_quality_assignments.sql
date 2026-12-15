ALTER TABLE manufacturing_order_steps
    ADD COLUMN IF NOT EXISTS quality_assignments_json JSON NULL;
