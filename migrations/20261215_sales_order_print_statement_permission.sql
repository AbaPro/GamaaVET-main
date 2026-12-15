START TRANSACTION;

INSERT INTO `permissions` (`module`, `name`, `key`, `description`)
VALUES ('sales', 'Orders - Print statement (بيان)', 'sales.orders.print_statement',
        'Generate and print the order statement (بيان) without requiring full invoice print access.')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `description` = VALUES(`description`);

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT DISTINCT r.id, p_new.id
FROM `roles` r
JOIN `permissions` p_new ON p_new.`key` = 'sales.orders.print_statement'
LEFT JOIN `role_permissions` rp_existing ON rp_existing.role_id = r.id
LEFT JOIN `permissions` p_existing
  ON p_existing.id = rp_existing.permission_id
  AND p_existing.`key` = 'sales.orders.print_invoice'
WHERE r.slug = 'admin' OR p_existing.id IS NOT NULL
ON DUPLICATE KEY UPDATE `role_id` = VALUES(`role_id`);

COMMIT;
