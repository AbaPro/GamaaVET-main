START TRANSACTION;

INSERT INTO permissions (`module`, `name`, `key`, `description`)
VALUES ('sales', 'Sales - View Pricing Summary', 'sales.orders.pricing_summary.view',
        'View estimated product costs and profit on accessible sales orders. Also requires View Order Price Info.')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `description` = VALUES(`description`);

INSERT INTO role_permissions (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM roles r
JOIN permissions p ON p.`key` = 'sales.orders.pricing_summary.view'
WHERE r.slug = 'admin'
ON DUPLICATE KEY UPDATE `role_id` = VALUES(`role_id`);

COMMIT;
