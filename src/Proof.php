<?php

declare(strict_types=1);

namespace QuietMetrics\Laravel;

use Illuminate\Http\Request;
use QuietMetrics\Client;
use QuietMetrics\Laravel\Middleware\HandleOptOut;

/**
 * Preuve de rendu : la directive `@quietMetricsProof` écrit dans la page un
 * jeton que le navigateur renverra, et la page vue serveur de la même requête
 * porte ce jeton. La page vue devient alors « confirmée par le navigateur ».
 *
 * Option du site : poser la directive EST l'activation, aucune clé de
 * configuration. Sans elle, rien ne change et aucun script n'est chargé.
 */
final class Proof
{
    /** Attribut de requête où le jeton attend la page vue de terminate(). */
    public const REQUEST_ATTRIBUTE = 'quiet_metrics.proof';

    public function __construct(private readonly Client $client) {}

    /**
     * La balise, ou une chaîne vide sans clé secrète ou pour un visiteur
     * exclu. Un seul jeton par requête, même si le gabarit appelle la
     * directive deux fois : la page vue n'en porte qu'un.
     */
    public function tag(Request $request): string
    {
        if (HandleOptOut::isOptedOut($request)) {
            return '';
        }

        $token = $request->attributes->get(self::REQUEST_ATTRIBUTE);
        if (! is_string($token)) {
            $token = $this->client->newProofToken();
            if ($token === null) {
                return '';
            }
            $request->attributes->set(self::REQUEST_ATTRIBUTE, $token);
        }

        return $this->client->proofTag($token);
    }
}
