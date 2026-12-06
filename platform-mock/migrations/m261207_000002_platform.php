<?php
declare(strict_types=1);

use yii\db\Migration;

final class m261207_000002_platform extends Migration
{
    public function up(): void
    {
        $this->createTable('registration', [
            'subscriber_id' => 'VARCHAR(255) PRIMARY KEY',
            'status' => $this->string(16)->notNull(),
        ]);
        $this->createTable('sms', [
            'id' => $this->bigPrimaryKey(),
            'destination' => $this->string(128)->notNull(),
            'message' => $this->text()->notNull(),
        ]);
    }
}
