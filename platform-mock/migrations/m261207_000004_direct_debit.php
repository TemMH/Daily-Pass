<?php
declare(strict_types=1);

use yii\db\Migration;

final class m261207_000004_direct_debit extends Migration
{
    public function up(): void
    {
        $this->execute("CREATE TABLE debit (
            external_id VARCHAR(128) PRIMARY KEY,
            subscriber_id VARCHAR(255) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            reference_id CHAR(32) NOT NULL UNIQUE,
            charged_at DATETIME(6) NOT NULL,
            INDEX (subscriber_id)
        )");
        $this->execute("CREATE TABLE debit_scenario (
            subscriber_id VARCHAR(255) PRIMARY KEY,
            response_code VARCHAR(32) NOT NULL,
            pause_at VARCHAR(16) NULL,
            waiting BOOLEAN NOT NULL DEFAULT FALSE
        )");
    }
}
