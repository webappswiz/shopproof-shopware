<?php declare(strict_types=1);

namespace Shopproof\Compliance\Controller;

use Doctrine\DBAL\Connection;
use Shopproof\Compliance\Notes\SalesTactics;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin API for the sales tactics check (decision 0055): the shop's active plugins and apps, by
 * technical name and label (each with the label in the default language and the technical name
 * as the text read), checked for countdown, recent sales pop up and review import plugins. Reads
 * only the shop's own database; nothing is stored and nothing leaves the shop.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
final class SalesTacticsController extends AbstractController
{
    public function __construct(
        private readonly SalesTactics $tactics,
        private readonly Connection $connection,
    ) {
    }

    #[Route(
        path: '/api/_action/shopproof/sales-tactics',
        name: 'api.action.shopproof.sales_tactics',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['plugin:read']],
        methods: ['GET']
    )]
    public function check(): JsonResponse
    {
        if (!$this->tactics->ready()) {
            return new JsonResponse(['ready' => false]);
        }
        $language = Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM);
        $rows = [
            ...$this->connection->fetchAllAssociative(
                'SELECT p.name AS name, pt.label AS label FROM plugin p
                 LEFT JOIN plugin_translation pt ON pt.plugin_id = p.id AND pt.language_id = :language
                 WHERE p.active = 1 ORDER BY p.name',
                ['language' => $language]
            ),
            ...$this->connection->fetchAllAssociative(
                'SELECT a.name AS name, at.label AS label FROM app a
                 LEFT JOIN app_translation at ON at.app_id = a.id AND at.language_id = :language
                 WHERE a.active = 1 ORDER BY a.name',
                ['language' => $language]
            ),
        ];

        return new JsonResponse(['ready' => true, ...$this->tactics->fromRows($rows)]);
    }
}
