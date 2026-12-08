<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Service\Pc;

use Joomla\CMS\Factory;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The names the photo cache gives a person's or a household's photo files.
 *
 * The cache sits under `media/com_cwmconnect/photos`, inside the web root.
 * Apache and IIS honour the `.htaccess` and `web.config` that keep it closed,
 * but nginx ignores both, so there a file anyone can name is a file anyone can
 * download. A file named by Planning Center id could be found by counting.
 * So each name is a keyed hash of the id instead: the same id always gives the
 * same name, which lets the sync overwrite and the removals find a person's
 * files from the id alone, and nobody without the site's secret can work the
 * name out. Pages never link these files; they go through the gated photo
 * proxy, which reads the name from the member's `image` value.
 *
 * People and households hash in separate domains, so person 455 and household
 * 455 don't share a name.
 *
 * @since  __DEPLOY_VERSION__
 */
final readonly class PhotoFileNames
{
    /**
     * Names for people's photos.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const string PERSON = 'person';

    /**
     * Names for household photos.
     *
     * @var    string
     * @since  __DEPLOY_VERSION__
     */
    public const string HOUSEHOLD = 'household';

    /**
     * @param   string  $key     The secret the names are hashed with.
     * @param   string  $domain  PERSON or HOUSEHOLD.
     *
     * @throws  \InvalidArgumentException  For an empty key, which anyone could
     *                                     hash with, or an unknown domain.
     *
     * @since   __DEPLOY_VERSION__
     */
    public function __construct(private string $key, private string $domain)
    {
        if ($key === '') {
            throw new \InvalidArgumentException('Photo file names need a secret key.');
        }

        if ($domain !== self::PERSON && $domain !== self::HOUSEHOLD) {
            throw new \InvalidArgumentException(\sprintf('Unknown photo name domain "%s".', $domain));
        }
    }

    /**
     * The names this site uses, keyed with its Global Configuration secret.
     *
     * @param   string  $domain  PERSON or HOUSEHOLD.
     *
     * @return  self
     *
     * @throws  \InvalidArgumentException  When the site has no secret.
     *
     * @since   __DEPLOY_VERSION__
     */
    public static function forSite(string $domain): self
    {
        return new self((string) Factory::getApplication()->get('secret', ''), $domain);
    }

    /**
     * The file name stem for one id: 32 hex characters (128 bits) of a keyed
     * SHA-256 hash.
     *
     * @param   int  $id  Planning Center person or household id.
     *
     * @return  string
     *
     * @since   __DEPLOY_VERSION__
     */
    public function stem(int $id): string
    {
        return substr(hash_hmac('sha256', 'cwmconnect-photo:' . $this->domain . ':' . $id, $this->key), 0, 32);
    }
}
