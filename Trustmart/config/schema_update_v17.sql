-- Keep private photo bytes out of the public uploads directory and list queries.
CREATE TABLE IF NOT EXISTS dispute_photos (
    dispute_id INT UNSIGNED NOT NULL PRIMARY KEY,
    jpeg MEDIUMBLOB NOT NULL,
    CONSTRAINT fk_dispute_photo FOREIGN KEY (dispute_id)
        REFERENCES disputes (dispute_id) ON DELETE CASCADE
) ENGINE=InnoDB;
