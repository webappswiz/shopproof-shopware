<?php declare(strict_types=1);

namespace Shopproof\Compliance\Controller;

use Shopproof\Compliance\Support\FoundAsk;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin API for the optional "How did you find Shopproof?" card. GET reads only the shop; POST
 * sends the answer, and only when the merchant pressed Send answer (Support/FoundAsk.php).
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
final class FoundController extends AbstractController
{
    public function __construct(
        private readonly FoundAsk $found,
        private readonly SystemConfigService $config,
    ) {
    }

    #[Route(
        path: '/api/_action/shopproof/found',
        name: 'api.action.shopproof.found',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system_config:read']],
        methods: ['GET']
    )]
    public function read(): JsonResponse
    {
        return new JsonResponse(['state' => $this->state()]);
    }

    #[Route(
        path: '/api/_action/shopproof/found',
        name: 'api.action.shopproof.found.answer',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['system_config:update']],
        methods: ['POST']
    )]
    public function answer(Request $request): JsonResponse
    {
        $input = $request->toArray();
        if ($this->state() !== '') {
            return new JsonResponse(['ok' => true, 'state' => $this->state()]);
        }
        if (($input['choice'] ?? '') === 'never') {
            $this->config->set(FoundAsk::CONFIG, 'never');

            return new JsonResponse(['ok' => true, 'state' => 'never']);
        }
        $answer = \is_string($input['answer'] ?? null) ? $input['answer'] : '';
        if (FoundAsk::url($answer) === '') {
            return new JsonResponse(['ok' => false, 'error' => 'answer'], 400);
        }
        $sent = $this->found->send($answer);
        if ($sent) {
            $this->config->set(FoundAsk::CONFIG, 'sent');
        }

        return new JsonResponse(['ok' => $sent, 'state' => $this->state()], $sent ? 200 : 502);
    }

    private function state(): string
    {
        return FoundAsk::clean($this->config->get(FoundAsk::CONFIG));
    }
}
