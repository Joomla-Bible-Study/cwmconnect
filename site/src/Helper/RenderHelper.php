<?php

/**
 * @package    Cwmconnect.Site
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Site\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryPrivacy;
use CWM\Component\Cwmconnect\Administrator\Service\Visibility\DirectoryViewer;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

/**
 * Front-end render helper: positions, family relations, addresses, phone fields,
 * birthday/anniversary lookups, search box, and assorted formatting utilities.
 *
 * Stateful around birthday and family-id iteration; instantiate per request.
 *
 * @since  2.0.0
 */
class RenderHelper
{
    /** @var int|null Year component used while iterating birthdays. */
    protected ?int $byear = null;

    /** @var int|null Month component used while iterating birthdays. */
    protected ?int $bmonth = null;

    /** @var int|null Day component used while iterating birthdays. */
    protected ?int $bday = null;

    /** @var int|null Last seen family unit id while iterating anniversaries. */
    protected ?int $f_id = null;

    /**
     * Resolve one or more position ids into either a bullet-separated label
     * string, or a boolean indicating whether the member is a team leader.
     *
     * @param   string       $conPosition  Single id or comma-separated ids.
     * @param   bool         $getInt       When true, returns true if any id matches the teamleader param.
     * @param   Registry|null $params       Parameter bag (required when $getInt is true).
     *
     * @return  string|bool
     *
     * @since   2.0.0
     */
    public function getPosition(string $conPosition, bool $getInt = false, ?Registry $params = null): string|bool
    {
        $positions = [];
        $db        = Factory::getContainer()->get(DatabaseInterface::class);

        if (str_contains($conPosition, ',')) {
            foreach (explode(',', $conPosition) as $id) {
                $query = $db->createQuery()
                    ->select($db->quoteName(['id', 'name']))
                    ->from($db->quoteName('#__cwmconnect_position'))
                    ->where($db->quoteName('id') . ' = ' . (int) $id);

                $positions[] = $db->setQuery($query)->loadObject();
            }
        } elseif ($conPosition !== '-1' && $conPosition !== '0' && $conPosition !== '') {
            $query = $db->createQuery()
                ->select($db->quoteName(['id', 'name']))
                ->from($db->quoteName('#__cwmconnect_position'))
                ->where($db->quoteName('id') . ' = ' . (int) $conPosition);

            $positions[] = $db->setQuery($query)->loadObject();
        }

        if ($getInt) {
            $teamleaders = $params?->get('teamleaders', '');

            foreach ($positions as $position) {
                if ($position && (string) $position->id === (string) $teamleaders) {
                    return true;
                }
            }

            return false;
        }

        $results = '';
        $n       = \count($positions);
        $pi      = 1;

        foreach ($positions as $position) {
            if (!$position) {
                continue;
            }

            $results .= '&bull; ' . $position->name . ($n !== $pi ? '<br />' : '');
            $pi++;
        }

        return $results;
    }

    /**
     * Load every member tied to a family unit, optionally filtered to a single
     * family position.
     *
     * @param   int     $fuId      Family unit id.
     * @param   string  $fm        Target family position; ignored when $children is true.
     * @param   bool    $children  When true, keep all members instead of filtering by $fm.
     *
     * @return  array<int, \stdClass>
     *
     * @since   2.0.0
     */
    public function getFamilyMembers(int $fuId, string $fm = '2', bool $children = false): array
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->createQuery()
            ->select('members.*')
            ->from($db->quoteName('#__cwmconnect_details', 'members'))
            ->where($db->quoteName('members.funitid') . ' = ' . (int) $fuId)
            ->order($db->quoteName('members.name') . ' DESC');

        $items = $db->setQuery($query)->loadObjectList();

        foreach ($items as $i => $item) {
            $params        = new Registry();
            $params->loadString($item->params);
            $item->params = $params;

            $attribs       = new Registry();
            $attribs->loadString($item->attribs);
            $item->attribs = $attribs;

            if ((int) $item->attribs->get('familypostion') !== (int) $fm && !$children) {
                unset($items[$i]);
            }
        }

        return array_values($items);
    }

    /**
     * Build the comma/and-separated string of children for a family.
     *
     * @param   int|array<int, \stdClass>  $families         Family unit id or an already-loaded member list.
     * @param   bool                       $from             When true, render plain names; otherwise link them.
     * @param   string|null                $oldChildrenRc    Trailing free-form text.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function getChildren(int|array $families, bool $from = false, ?string $oldChildrenRc = null): string
    {
        if (is_int($families)) {
            $families = $this->getFamilyMembers($families, '2', true);
        }

        if (!is_array($families)) {
            $families = [0 => $families];
        }

        $n    = \count($families);
        $i    = $n;
        $name = '';

        foreach ($families as $member) {
            if (!isset($member->attribs) || (int) $member->attribs->get('familypostion') !== 2) {
                $i--;
                continue;
            }

            if (($n === $i && $n < 2) || ($n === 2 && $n === $i)) {
                $name .= $this->getMemberStatus($member, $from) . ' ';
            } elseif ($n > 2 && $i > 1) {
                $name .= $this->getMemberStatus($member, $from) . ', ';
            } elseif ($i === 1 && $n >= 2) {
                $name .= '&amp; ' . $this->getMemberStatus($member, $from);
            }

            $i--;
        }

        if ($name === '' && empty($oldChildrenRc)) {
            return '';
        }

        return '<span class="jicons-text">' . Text::_('COM_CWMCONNECT_CHILDREN') . ': </span>'
            . ($name !== '' ? $name . ' ' : '') . ($oldChildrenRc ?? '');
    }

    /**
     * Resolve a member's spouse by walking the family.
     *
     * @param   int   $fuId            Family unit id.
     * @param   int   $familyPosition  Family position of the querying member.
     * @param   bool  $from            When true, render plain name; otherwise link.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function getSpouse(int $fuId, int $familyPosition, bool $from = false): string
    {
        $fm      = $familyPosition === 1 ? '0' : '1';
        $members = $this->getFamilyMembers($fuId, $fm);
        $spouse  = '';

        foreach ($members as $member) {
            $spouse = $this->getMemberStatus($member, $from);
        }

        return $spouse;
    }

    /**
     * Render the link / plain name for a member according to their mstatus.
     *
     * @param   object  $member  Member record.
     * @param   bool    $from    When true, render plain name; otherwise link.
     *
     * @return  string
     *
     * @since   2.0.0
     */
    public function getMemberStatus(object $member, bool $from = false): string
    {
        $href = 'index.php?option=com_cwmconnect&view=profile&id=' . (int) $member->id;
        $name = $member->name;

        return match ((string) $member->mstatus) {
            '0', '1' => $from ? $name : '<a href="' . $href . '">' . $name . '</a>',
            '2'      => $from ? $name : '<a href="' . $href . '">( ' . $name . ' )</a>',
            '3'      => $from ? $name : '<span style="color: gray;"><a href="' . $href . '">( ' . $name . ' )</a></span>',
            default  => '',
        };
    }

    /**
     * @return  int  Bootstrap span width for the requested row count.
     * @since   2.0.0
     */
    public function rowWidth(int $rowsPerPage): int
    {
        return (int) (12 / max(1, $rowsPerPage));
    }

    /**
     * Group a list of objects by a property, preserving insertion order within
     * each bucket. Returns the buckets sorted by key.
     *
     * @param   array{items: array<int, object>, field: string, description?: string}  $args
     *
     * @return  array<string, array<int, object>>
     *
     * @since   2.0.0
     */
    public function groupit(array $args): array
    {
        $items  = $args['items'] ?? [];
        $field  = $args['field'] ?? '';
        $result = [];

        foreach ($items as $item) {
            $key = !empty($item->$field) ? (string) $item->$field : 'nomatch';

            $result[$key] ??= [];
            $result[$key][] = $item;
        }

        ksort($result);

        return $result;
    }

    /**
     * Split a member's name into a `(firstname, middlename, lastname, card_name)`
     * object. Accepts both "Last, First Middle" and "First Middle Last" forms.
     *
     * @param   string  $name  Raw name.
     *
     * @return  \stdClass
     *
     * @since   2.0.0
     */
    public function getName(string $name): \stdClass
    {
        $name      = trim($name);
        $nameArray = explode(',', $name);
        $middle    = '';

        if (\count($nameArray) > 1) {
            $lastname        = trim($nameArray[0]);
            $cardName        = $lastname;
            $nameAndMid      = trim($nameArray[1]);
            $firstname       = '';

            if ($nameAndMid !== '') {
                $parts     = explode(' ', $nameAndMid);
                $firstname = $parts[0];
                $middle    = $parts[1] ?? '';
                $cardName  = $firstname . ' ' . ($middle !== '' ? $middle . ' ' : '') . $cardName;
            }
        } else {
            $parts     = explode(' ', $name);
            $middle    = \count($parts) > 2 ? $parts[1] : '';
            $firstname = array_shift($parts);
            $lastname  = \count($parts) ? end($parts) : '';
            $cardName  = $firstname
                . ($middle !== '' ? ' ' . $middle : '')
                . ($lastname !== '' ? ' ' . $lastname : '');
        }

        $result             = new \stdClass();
        $result->firstname  = $firstname;
        $result->middlename = $middle;
        $result->lastname   = $lastname ?? '';
        $result->card_name  = $cardName;

        return $result;
    }

    /**
     * Return per-day birthday entries for the configured month.
     *
     * @param   Registry  $params  Component / menu parameter bag.
     *
     * @return  array<int, array{name: string, id: int, day: int, access: int}>
     *
     * @since   2.0.0
     */
    public function getBirthdays(Registry $params): array
    {
        $user   = Factory::getApplication()->getIdentity();
        $groups = implode(',', $user ? $user->getAuthorisedViewLevels() : [1]);
        $db     = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->createQuery()
            ->select('a.*')
            ->from($db->quoteName('#__cwmconnect_details', 'a'))
            ->where('a.access IN (' . $groups . ')')
            // Members are uncategorised unless an administrator files them, so
            // a category's access applies only to those in one.
            ->join('LEFT', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->where('(a.catid = 0 OR c.access IN (' . $groups . '))')
            ->where('a.published = 1')
            // Children's birthdays are left out: a child is shown only to
            // their own household, and this list is shown to every member.
            ->where('a.is_child = 0');

        $this->applyCategoryStateJoins($query, $db);

        $nullDate = $db->quote($db->getNullDate());
        $nowDate  = $db->quote(Factory::getDate()->toSql());

        $query->where('(a.publish_up = ' . $nullDate . ' OR a.publish_up <= ' . $nowDate . ')')
            ->where('(a.publish_down = ' . $nullDate . ' OR a.publish_down >= ' . $nowDate . ')');

        $month = $params->get('month', date('m'));

        if ((string) $month === '0') {
            $month = date('m');
        }

        $query->where('MONTH(a.birthdate) = ' . (int) $month)
            ->where('a.birthdate != ' . $db->quote('0000-00-00'))
            ->order('DAY(a.birthdate) ASC');

        $records = $this->shownTo($db->setQuery($query)->loadObjectList() ?: [], 'birthdate', $user, $db);
        $results = [];

        foreach ($records as $record) {
            [$date]                                        = explode(' ', $record->birthdate);
            [$this->byear, $this->bmonth, $this->bday]     = array_map('intval', explode('-', $date));

            $results[] = [
                'name'   => $record->name,
                'id'     => (int) $record->id,
                'day'    => (int) $this->bday,
                'access' => (int) $record->access,
            ];
        }

        return $results;
    }

    /**
     * Return per-day anniversary entries for the configured month.
     *
     * Family rows collapse multiple members into the family record; standalone
     * members surface as individuals.
     *
     * @param   Registry  $params  Component / menu parameter bag.
     *
     * @return  array<int, array{name: string, id: int, day: int, access: int}>
     *
     * @since   2.0.0
     */
    public function getAnniversary(Registry $params): array
    {
        $user   = Factory::getApplication()->getIdentity();
        $groups = implode(',', $user ? $user->getAuthorisedViewLevels() : [1]);
        $db     = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->createQuery()
            ->select('a.*')
            ->select('f.name as f_name, f.id as f_id')
            ->from($db->quoteName('#__cwmconnect_details', 'a'))
            ->where('a.access IN (' . $groups . ')')
            ->join('LEFT', $db->quoteName('#__categories', 'c') . ' ON c.id = a.catid')
            ->where('(a.catid = 0 OR c.access IN (' . $groups . '))')
            ->where('a.published = 1')
            ->join('LEFT OUTER', $db->quoteName('#__cwmconnect_familyunit', 'f') . ' ON f.id = a.funitid');

        $this->applyCategoryStateJoins($query, $db);

        $nullDate = $db->quote($db->getNullDate());
        $nowDate  = $db->quote(Factory::getDate()->toSql());

        $query->where('(a.publish_up = ' . $nullDate . ' OR a.publish_up <= ' . $nowDate . ')')
            ->where('(a.publish_down = ' . $nullDate . ' OR a.publish_down >= ' . $nowDate . ')');

        $month = $params->get('month', date('m'));

        if ((string) $month === '0') {
            $month = date('m');
        }

        $query->where('MONTH(a.anniversary) = ' . (int) $month)
            ->where('a.anniversary != ' . $db->quote('0000-00-00'))
            ->order('DAY(a.anniversary) ASC');

        $records = $this->shownTo($db->setQuery($query)->loadObjectList() ?: [], 'anniversary', $user, $db);
        $results = [];

        foreach ($records as $i => $record) {
            // A calendar date: null converts no timezone (false would move it
            // into the site's, a day early west of UTC).
            $date         = HTMLHelper::_('date', $record->anniversary, Text::_('DATE_FORMAT_LC4'), null);
            [, , $bday]   = explode('-', $date);

            if ($record->f_name && (int) $record->f_id !== $this->f_id) {
                $this->f_id = (int) $record->f_id;
                $results[]  = [
                    'name'   => $record->f_name,
                    'id'     => (int) $record->f_id,
                    'day'    => (int) $bday,
                    'access' => (int) $record->access,
                ];
            } elseif (!$record->f_name) {
                $results[] = [
                    'name'   => $record->name,
                    'id'     => (int) $record->id,
                    'day'    => (int) $bday,
                    'access' => (int) $record->access,
                ];
            } else {
                $this->f_id = null;
                unset($records[$i]);
            }
        }

        return $results;
    }

    /**
     * Generate a random alphanumeric password. Not cryptographically strong —
     * used only for placeholder defaults that are immediately re-prompted.
     *
     * @since   2.0.0
     */
    public function randomPassword(int $length = 8): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*()_-=+;:,.?';

        return substr(str_shuffle($chars), 0, $length);
    }

    /**
     * The members whose date the viewer may see. One who hid themselves, or
     * hid this date, is left out unless the viewer sees past members' choices;
     * an anniversary is hidden for the whole household when anyone in it
     * hides it.
     *
     * @param   list<object>       $records  Member rows (`a.*`).
     * @param   string             $detail   'birthdate' or 'anniversary'.
     * @param   User|null          $user     Who is looking.
     * @param   DatabaseInterface  $db       Database to read households' choices from.
     *
     * @return  list<object>
     *
     * @since   __DEPLOY_VERSION__
     */
    private function shownTo(array $records, string $detail, ?User $user, DatabaseInterface $db): array
    {
        $viewer = DirectoryViewer::forUser($user, $db);

        new DirectoryPrivacy($db)->apply($records, $viewer);

        return array_values(array_filter(
            $records,
            static fn(object $record): bool => ($viewer->seesAllOf($record) || (int) $record->display_in_directory === 1)
                && !\in_array($detail, $record->hidden_details ?? [], true),
        ));
    }

    /**
     * Attach the "category-and-ancestors are published" subquery to a query.
     */
    private function applyCategoryStateJoins(\Joomla\Database\QueryInterface $query, DatabaseInterface $db): void
    {
        $query->select('c.published as cat_published, CASE WHEN badcats.id is null THEN c.published ELSE 0 END AS parents_published');

        $subquery  = 'SELECT cat.id as id FROM #__categories AS cat JOIN #__categories AS parent ';
        $subquery .= 'ON cat.lft BETWEEN parent.lft AND parent.rgt ';
        $subquery .= 'WHERE parent.extension = ' . $db->quote('com_cwmconnect');
        $subquery .= ' AND parent.published != 1 GROUP BY cat.id';

        $query->join('LEFT OUTER', '(' . $subquery . ') AS badcats ON badcats.id = c.id');
    }
}
