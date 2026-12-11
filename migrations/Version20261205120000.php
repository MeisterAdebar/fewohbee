<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Journal reports: private accounts of the booking journal (withdrawals and deposits of the
 * owner, which the reports keep apart from revenue and expenses) and the template type of the
 * report PDFs. Existing accounts stay unmarked; which of them are private is the operator's to
 * decide in the journal settings.
 */
final class Version20261205120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark accounting accounts as private accounts, add the template type of journal reports';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE accounting_accounts ADD is_private_account TINYINT(1) DEFAULT 0 NOT NULL');
        $this->addSql("INSERT INTO template_types (name, icon) SELECT 'TEMPLATE_JOURNAL_REPORT_PDF', 'fa-file-pdf' WHERE NOT EXISTS (SELECT 1 FROM template_types WHERE name = 'TEMPLATE_JOURNAL_REPORT_PDF')");
    }

    public function down(Schema $schema): void
    {
        // Only the marks are lost: the reports then count private accounts by their type again.
        $this->addSql('ALTER TABLE accounting_accounts DROP is_private_account');
        // Report templates the operator made go with their type: language variants first
        $this->addSql("DELETE t FROM templates t INNER JOIN template_types tt ON tt.id = t.template_type_id WHERE tt.name = 'TEMPLATE_JOURNAL_REPORT_PDF' AND t.base_template_id IS NOT NULL");
        $this->addSql("DELETE t FROM templates t INNER JOIN template_types tt ON tt.id = t.template_type_id WHERE tt.name = 'TEMPLATE_JOURNAL_REPORT_PDF'");
        $this->addSql("DELETE FROM template_types WHERE name = 'TEMPLATE_JOURNAL_REPORT_PDF'");
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
