START TRANSACTION;

INSERT INTO `permissions` (`module`, `name`, `key`, `description`)
VALUES ('finance', 'Finance - Accept money transfers', 'finance.transfers.accept',
        'Accept pending money transfers assigned to the user and update the sender and receiver balances')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `description` = VALUES(`description`);

INSERT INTO `role_permissions` (`role_id`, `permission_id`)
SELECT r.id, p.id
FROM `roles` r
JOIN `permissions` p ON p.`key` = 'finance.transfers.accept'
WHERE r.slug = 'admin'
ON DUPLICATE KEY UPDATE `role_id` = VALUES(`role_id`);

COMMIT;
