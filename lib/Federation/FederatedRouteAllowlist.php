<?php
declare(strict_types=1);

namespace OCA\TeamHub\Federation;

/**
 * The routes a member on another server may reach on a team this server owns
 * (v4.22.16, DESIGN §2.325).
 *
 * One file says which: `appinfo/federation-routes.json`, read here by the
 * owner's {@see FederationGateway} and by the member's frontend, which uses it
 * to decide which calls go through the proxy. Each entry is a copy of its
 * line in `appinfo/routes.php` (name, verb, url, requirements), and
 * `npm run check:federated-routes` refuses one that is not, so the two files
 * cannot drift into a route the gateway would dispatch to a method nobody
 * meant to open.
 *
 * Anything not listed answers 403. Admin, Manage team, invite and attachment
 * routes are refused by the gate as well, whatever the file says.
 *
 * A DI leaf: no constructor arguments.
 */
class FederatedRouteAllowlist {

    /** The protocol this server speaks; a different major is refused. */
    public const PROTOCOL = 1;

    /** @var list<array{name: string, verb: string, url: string, requirements?: array<string, string>}>|null */
    private ?array $routes = null;

    /**
     * The route a federated call names, or null when it is not allowed.
     *
     * @return array{name: string, controller: class-string, method: string, params: array<string, string>}|null
     */
    public function match(string $verb, string $path): ?array {
        $verb = strtoupper($verb);
        $path = '/' . ltrim((string)parse_url($path, PHP_URL_PATH), '/');

        foreach ($this->routes() as $route) {
            if ($route['verb'] !== $verb) {
                continue;
            }
            $params = $this->matchUrl($route['url'], $route['requirements'] ?? [], $path);
            if ($params === null) {
                continue;
            }
            [$controller, $method] = explode('#', $route['name'], 2);
            return [
                'name'       => $route['name'],
                'controller' => 'OCA\\TeamHub\\Controller\\' . ucfirst($controller) . 'Controller',
                'method'     => $method,
                'params'     => $params,
            ];
        }
        return null;
    }

    /** @return list<array{name: string, verb: string, url: string, requirements?: array<string, string>}> */
    public function routes(): array {
        if ($this->routes !== null) {
            return $this->routes;
        }
        $file = dirname(__DIR__, 2) . '/appinfo/federation-routes.json';
        $data = is_readable($file) ? json_decode((string)file_get_contents($file), true) : null;
        $this->routes = is_array($data['routes'] ?? null) ? array_values($data['routes']) : [];
        return $this->routes;
    }

    /**
     * The URL's placeholders filled from the path, or null when it does not
     * match. A placeholder without a requirement takes one path segment,
     * as Symfony's router does for the same route.
     *
     * @param array<string, string> $requirements
     * @return array<string, string>|null
     */
    private function matchUrl(string $url, array $requirements, string $path): ?array {
        $names   = [];
        $pattern = preg_replace_callback('/\\\\\{(\w+)\\\\\}/', static function (array $m) use (&$names, $requirements): string {
            // A named group per placeholder, so a requirement that has a
            // group of its own cannot shift the others.
            $group   = 'p' . count($names);
            $names[] = $m[1];
            $req     = $requirements[$m[1]] ?? '[^/]+';
            return '(?P<' . $group . '>' . str_replace('#', '\\#', $req) . ')';
        }, preg_quote($url, '#'));

        if (!preg_match('#^' . $pattern . '$#', $path, $m)) {
            return null;
        }
        $params = [];
        foreach ($names as $i => $name) {
            $params[$name] = rawurldecode($m['p' . $i]);
        }
        return $params;
    }
}
