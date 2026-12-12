<?php
namespace Omeka\Db\Migrations;

use Doctrine\DBAL\Connection;
use Omeka\Db\Migration\MigrationInterface;

/**
 * Trim the white space around the local names of classes and properties, as
 * the API now trims them, so a vocabulary imported from a file that named a
 * term rdf:about="#timeOfPublication " can be updated from one without the
 * space.
 */
class TrimTermLocalNames implements MigrationInterface
{
    public function up(Connection $conn)
    {
        // TRIM() removes spaces, the white space local names have in practice.
        // IGNORE leaves a name its vocabulary already has trimmed, and the WHERE
        // a name of only spaces.
        foreach (['resource_class', 'property'] as $table) {
            $conn->executeStatement(sprintf(
                "UPDATE IGNORE %s SET local_name = TRIM(local_name) WHERE TRIM(local_name) <> ''",
                $table
            ));
        }
    }
}
