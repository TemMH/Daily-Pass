<?php
declare(strict_types=1);

use yii\db\Migration;

final class m261207_000001_subscriptions extends Migration
{
    public function up(): void
    {
        $this->createTable('subscription', [
            'id' => $this->bigPrimaryKey(),
            'msisdn' => $this->string(128)->notNull()->unique(),
            'subscriber_id' => $this->string(255)->notNull()->unique(),
            'state' => $this->string(16)->notNull()->defaultValue('INACTIVE'),
            'stopped' => $this->boolean()->notNull()->defaultValue(false),
            'cancel_pending' => $this->boolean()->notNull()->defaultValue(false),
            'pending_sms' => $this->string(16),
            'event_time' => $this->dateTime(6),
        ]);
        $this->createTable('subscription_event', [
            'event_key' => 'CHAR(64) PRIMARY KEY',
            'subscriber_id' => $this->string(255)->notNull(),
            'status' => $this->string(16)->notNull(),
            'event_time' => $this->dateTime(6)->notNull(),
            'outcome' => $this->string(16)->notNull(),
        ]);
    }
}
