<?php

declare(strict_types=1);

/**
 * Saito - The Threaded Web Forum
 *
 * @copyright Copyright (c) the Saito Project Developers
 * @link https://github.com/Schlaefer/Saito
 * @license http://opensource.org/licenses/MIT
 */

namespace Admin\Controller;

use App\Controller\Component\CacheSupportComponent;
use Saito\Event\SaitoEventManager;

/**
 * @property CacheSupportComponent $CacheSupport
 */
class AdminsController extends AdminAppController
{
    /**
     * What the "PHP Info" page shows: everything but the environment and the
     * request. Those two sections print the database URL with its password,
     * the security salts and the mail credentials — wherever they come from,
     * config/.env or the FPM pool — and the administrator's own session
     * cookie. An administrator is not the person who runs the server, and
     * with the salts one could have signed in as the owner.
     *
     * @var int
     */
    public const PHPINFO_SECTIONS = INFO_ALL & ~INFO_ENVIRONMENT & ~INFO_VARIABLES;


    public $helpers = ['Sitemap.Sitemap'];

    /**
     * Amdin area homepage.
     *
     * @return void
     */
    public function index()
    {
    }

    /**
     * Show PHP-info
     *
     * @return void
     */
    public function phpinfo()
    {
        $this->set('sections', self::PHPINFO_SECTIONS);
    }

    /**
     * Empty out all caches
     *
     * @return \Cake\Http\Response
     */
    public function emptyCaches(): \Cake\Http\Response
    {
        // Flushing every cache is a state change, and a cheap one to
        // repeat — it must not be reachable by GET.
        $this->request->allowMethod(['post']);

        $this->CacheSupport->clear();
        $this->Flash->set(__('Caches cleared.'), ['element' => 'success']);

        return $this->redirect($this->referer());
    }

    /**
     * List all plugins
     *
     * @return void
     */
    public function plugins()
    {
        $plugins = SaitoEventManager::getInstance()
            ->dispatch('saito.plugin.admin.plugins.request');
        $this->set(compact('plugins'));
    }
}
