<?php
namespace verbb\auth\migrations;

use craft\db\Migration;
use craft\helpers\Db;

/**
 * Indexes tokens by owner and reference. Plugins find their token this way on every provider request, and without an
 * index each lookup read the whole table, which grows with every account Social Login connects.
 */
class m261216_000000_token_owner_reference_index extends Migration
{
    // Constants
    // =========================================================================

    public const TABLE = '{{%auth_oauth_tokens}}';
    public const COLUMNS = ['ownerHandle', 'reference'];


    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists(self::TABLE)) {
            return true;
        }

        // Not unique, as nothing stops an owner saving more than one token for a reference, and lookups take the newest.
        if (Db::findIndex(self::TABLE, self::COLUMNS, false, $this->db) === null) {
            $this->createIndex(null, self::TABLE, self::COLUMNS, false);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261216_000000_token_owner_reference_index cannot be reverted.\n";

        return false;
    }
}
