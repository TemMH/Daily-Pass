<?php
declare(strict_types=1);

use yii\db\Migration;

final class m261207_000005_registration_events extends Migration
{
    public function up(): void
    {
        $this->addColumn('registration', 'event_time', 'DATETIME(6) NULL');
        $this->addColumn('registration', 'stopped', $this->boolean()->notNull()->defaultValue(false));
        $this->update('registration', ['stopped' => true], ['status' => 'UNREGISTERED']);
    }

    public function down(): void
    {
        $this->dropColumn('registration', 'stopped');
        $this->dropColumn('registration', 'event_time');
    }
}

