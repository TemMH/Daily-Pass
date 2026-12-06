<?php
declare(strict_types=1);

use yii\db\Migration;

final class m261207_000003_daily_billing extends Migration
{
    public function up(): void
    {
        $this->execute("CREATE TABLE daily_charge (
            id BIGINT PRIMARY KEY AUTO_INCREMENT,
            subscription_id BIGINT NOT NULL,
            billing_day DATE NOT NULL,
            external_id CHAR(64) NOT NULL UNIQUE,
            amount DECIMAL(12,2) NOT NULL,
            status VARCHAR(16) NOT NULL,
            attempt_count INT NOT NULL DEFAULT 0,
            next_attempt_at DATETIME NULL,
            reference_id VARCHAR(255) NULL,
            receipt_status VARCHAR(16) NULL,
            UNIQUE (subscription_id, billing_day),
            FOREIGN KEY (subscription_id) REFERENCES subscription(id)
        )");
        $this->execute("CREATE TABLE charge_attempt (
            charge_id BIGINT NOT NULL,
            sequence_no INT NOT NULL,
            status_code VARCHAR(32) NOT NULL,
            attempted_at DATETIME(6) NOT NULL,
            reference_id VARCHAR(255) NULL,
            PRIMARY KEY (charge_id, sequence_no),
            FOREIGN KEY (charge_id) REFERENCES daily_charge(id)
        )");
    }
}
