<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace App\Middleware;

use App\Model\Table\SettingsTable;
use Cake\Core\Configure;
use Cake\Http\Response;
use Cake\ORM\TableRegistry;
use Cake\Routing\Router;
use Installer\Lib\InstallerState;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Saito\App\SaltCheck;

/**
 * Loads Settings from DB into Configure.
 *
 * PSR-15 middleware (Cake 4 dropped the double-pass __invoke style).
 */
class SaitoBootstrapMiddleware implements MiddlewareInterface
{
    /**
     * @inheritDoc
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        //// trusted reverse proxies (opt-in)
        // Saito reads the client IP (login throttle, online-list hash) from
        // `clientIp()`, which returns REMOTE_ADDR unless the request is told
        // which upstream proxies to trust. Behind a reverse proxy (e.g. the
        // Anubis/nginx chain) that leaves every request looking like it came
        // from the proxy — one attacker could then exhaust the shared throttle
        // for everyone, or evade a per-IP measure.
        //
        // The recommended fix stays at the web-server layer (nginx real_ip
        // rewriting REMOTE_ADDR to the true client). For deployments that
        // cannot do that, list the trusted proxy IPs in
        // `Configure::write('Saito.trustedProxies', ['127.0.0.1', …])` and
        // clientIp() will resolve the real client from X-Forwarded-For.
        // Default is empty → unchanged behaviour, and no proxy is trusted
        // unless explicitly configured (never trust X-Forwarded-For blindly).
        $trustedProxies = (array)Configure::read('Saito.trustedProxies', []);
        if ($trustedProxies !== [] && $request instanceof \Cake\Http\ServerRequest) {
            $request->setTrustedProxies($trustedProxies);
        }

        //// start installer
        $url = $request->getUri()->getPath();
        if (!Configure::read('Saito.installed')) {
            if (strpos($url, '.')) {
                // Don't serve anything except existing assets and installer routes.
                // Automatic browser favicon.ico request messes-up installer state.
                return new Response(['status' => 503]);
            }
            // Cake 4 reads routing fields from the 'params' attribute, not
            // from individual attributes.
            $params = (array)$request->getAttribute('params', []);
            $params['plugin'] = 'Installer';
            // Keep the action only for the installer's own routes. Anything else
            // arrives with whatever action its normal route resolved to, and
            // InstallController has no such method — the front page used to work
            // by coincidence, because the root route's action happened to be
            // named `index` as well.
            if (($params['controller'] ?? null) !== 'Install') {
                $params['action'] = 'index';
            }
            $params['controller'] = 'Install';
            $request = $request->withAttribute('params', $params);

            return $handler->handle($request);
        } elseif (strpos($url, 'install/finished')) {
            //// User has has removed installer token. Installer no longer available.
            InstallerState::reset();

            return (new Response())->withLocation(Router::url('/'));
        }

        // An installed forum: the installer is past the point where it would
        // have replaced the placeholder, so finding it now is a fault.
        SaltCheck::logOncePerDay();

        //// load settings
        $tableLocator = TableRegistry::getTableLocator();
        /** @var SettingsTable $settingsTable */
        $settingsTable = $tableLocator->get('Settings');
        $settingsTable->load(Configure::read('Saito.Settings'));

        //// start updater
        $updated = Configure::read('Saito.updated');
        if (!$updated) {
            $dbVersion = Configure::read('Saito.Settings.db_version');
            $saitoVersion = Configure::read('Saito.v');
            if ($dbVersion !== $saitoVersion) {
                $params = (array)$request->getAttribute('params', []);
                $params['plugin'] = 'Installer';
                $params['controller'] = 'Updater';
                $params['action'] = 'start';
                $request = $request->withAttribute('params', $params);
            }
        }

        return $handler->handle($request);
    }
}
