CREATE TABLE IF NOT EXISTS user_location_assignments (
    user_id INT NOT NULL,
    location_id INT NOT NULL,
    PRIMARY KEY (user_id, location_id),
    KEY location_users (location_id, user_id),
    CONSTRAINT user_location_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT user_location_location_fk FOREIGN KEY (location_id) REFERENCES locations (id) ON DELETE CASCADE
) ENGINE=InnoDB;

INSERT INTO permissions (`module`, `name`, `key`, `description`) VALUES
    ('locations', 'Locations - View', 'locations.view', 'View assigned factory locations'),
    ('locations', 'Locations - Create', 'locations.create', 'Create factory locations'),
    ('locations', 'Locations - Edit', 'locations.edit', 'Edit or delete accessible factory locations')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `description` = VALUES(`description`);
