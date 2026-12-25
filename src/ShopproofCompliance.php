<?php declare(strict_types=1);

namespace Shopproof\Compliance;

use Doctrine\DBAL\Connection;
use Shopproof\Compliance\Installer\CustomFieldInstaller;
use Shopproof\Compliance\Installer\ImportEncoding;
use Shopproof\Compliance\Installer\ImportExportProfileInstaller;
use Shopproof\Compliance\Installer\MailTemplateInstaller;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;

/**
 * EU Compliance by Shopproof for Shopware 6.7.
 *
 * Runs entirely on the shop's own server. The only outside request is the daily download of the
 * public Shopproof rules file, and only when the merchant asks for it. Withdrawal records and the
 * proof log stay in the shop's own database.
 */
class ShopproofCompliance extends Plugin
{
    /**
     * Tables this plugin owns. Removed on uninstall unless the merchant keeps the data.
     */
    public const TABLES = ['shopproof_rules_cache', 'shopproof_withdrawal_request', 'shopproof_proof_log', 'shopproof_cancellation', 'shopproof_price_history', 'shopproof_assistant'];

    public function install(InstallContext $installContext): void
    {
        parent::install($installContext);
        $this->customFields()?->install($installContext->getContext());
        $this->mailTemplates()?->install();
        $this->importProfiles()?->install($installContext->getContext());
        $this->repairImportedText();
    }

    public function update(UpdateContext $updateContext): void
    {
        parent::update($updateContext);
        $this->customFields()?->install($updateContext->getContext());
        $this->mailTemplates()?->install();
        $this->importProfiles()?->install($updateContext->getContext());
        $this->repairImportedText();
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $connection = $this->container?->get(Connection::class);
        if (!$connection instanceof Connection) {
            return;
        }

        $customFields = $this->customFields();
        $customFields?->removeValues();
        $customFields?->uninstall($uninstallContext->getContext());

        $this->mailTemplates()?->uninstall();
        $this->importProfiles()?->uninstall($uninstallContext->getContext());
        foreach (self::TABLES as $table) {
            $connection->executeStatement(\sprintf('DROP TABLE IF EXISTS `%s`', $table));
        }
        $connection->executeStatement(
            'DELETE FROM system_config WHERE configuration_key LIKE :prefix',
            ['prefix' => 'ShopproofCompliance.%']
        );
    }

    /**
     * Product safety details imported from a Windows-1252 file before 0.9.24 were stored as bytes
     * the shop cannot read, and the product page fails until they are repaired. A failure here never
     * stops the install or update.
     */
    private function repairImportedText(): void
    {
        $connection = $this->container?->get(Connection::class);
        if (!$connection instanceof Connection) {
            return;
        }
        try {
            ImportEncoding::repairStored($connection);
        } catch (\Throwable) {
            // The next update tries again; importing the file once more also repairs the product.
        }
    }

    /**
     * Built by hand because the plugin's own services are not in the container during install and
     * uninstall.
     */
    private function customFields(): ?CustomFieldInstaller
    {
        $repository = $this->container?->get('custom_field_set.repository');
        $connection = $this->container?->get(Connection::class);
        if (!$repository instanceof EntityRepository || !$connection instanceof Connection) {
            return null;
        }

        return new CustomFieldInstaller($repository, $connection);
    }

    private function importProfiles(): ?ImportExportProfileInstaller
    {
        $repository = $this->container?->get('import_export_profile.repository');
        $connection = $this->container?->get(Connection::class);

        return $repository instanceof EntityRepository ? new ImportExportProfileInstaller($repository, $connection instanceof Connection ? $connection : null) : null;
    }

    private function mailTemplates(): ?MailTemplateInstaller
    {
        $connection = $this->container?->get(Connection::class);

        return $connection instanceof Connection ? new MailTemplateInstaller($connection) : null;
    }
}
