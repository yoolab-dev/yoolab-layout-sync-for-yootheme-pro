<?php

// Fixture of tests/e2e/rights.sh on Joomla: a Manager (`lse2e-client`: may open the YOOtheme customizer,
// is not a Super User) and an article in a category closed to Managers. Goes through Joomla's own tables,
// because the permissions live in the assets they maintain.
//   create <password> · trash-article (deletes it for good) · delete (removes everything)
define('_JEXEC', 1);
define('JPATH_BASE', '/var/www/html/administrator');
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Category;
use Joomla\CMS\Table\Content;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserHelper;
use Joomla\Database\DatabaseInterface;

$container = Factory::getContainer();
$container->alias('session.cli', 'session')->alias(\Joomla\Session\SessionInterface::class, 'session.cli');
Factory::$application = $container->get(\Joomla\CMS\Application\ConsoleApplication::class);
Factory::$application->createExtensionNamespaceMap(); // the user plugins run when a user is saved
$db = $container->get(DatabaseInterface::class);
$find = static fn(string $table, string $alias): int => (int) $db->setQuery(
    $db->getQuery(true)->select('id')->from($table)->where($db->quoteName('alias') . ' = ' . $db->quote($alias)),
)->loadResult();

$dropArticle = static function () use ($db, $find): void {
    if ($id = $find('#__content', 'lse2e-rights')) {
        (new Content($db))->delete($id) || exit("article not deleted\n");
        $db->setQuery("DELETE FROM #__workflow_associations WHERE item_id = {$id} AND extension = 'com_content.article'")->execute();
    }
};
$dropArticle();
if (($argv[1] ?? '') === 'trash-article') {
    exit("deleted\n");
}
if ($id = $find('#__categories', 'lse2e-closed')) {
    (new Category($db))->delete($id);
}
if ($id = UserHelper::getUserId('lse2e-client')) {
    (new User($id))->delete();
}
if (($argv[1] ?? '') !== 'create') {
    exit("deleted\n");
}

$manager = 6;
$user = new User();
$data = ['name' => 'LS E2E client', 'username' => 'lse2e-client', 'email' => 'lse2e-client@example.test',
    'password' => $argv[2], 'password2' => $argv[2], 'groups' => [$manager]];
$user->bind($data) && $user->save() || exit('user: ' . $user->getError() . "\n");

$category = new Category($db);
$category->setLocation(1, 'last-child');
$row = ['title' => 'LS E2E closed', 'alias' => 'lse2e-closed', 'extension' => 'com_content', 'published' => 1, 'access' => 1,
    'language' => '*', 'params' => '{}', 'metadata' => '{}', 'rules' => ['core.edit' => [$manager => 0], 'core.edit.own' => [$manager => 0]]];
$category->bind($row) && $category->check() && $category->store() || exit('category: ' . $category->getError() . "\n");

$article = new Content($db);
$row = ['title' => 'LS E2E rights', 'alias' => 'lse2e-rights', 'introtext' => '', 'fulltext' => '', 'state' => 1, 'access' => 1,
    'catid' => $category->id, 'language' => '*', 'images' => '{}', 'urls' => '{}', 'attribs' => '{}', 'metadata' => '{}', 'created_by' => 0];
$article->bind($row) && $article->check() && $article->store() || exit('article: ' . $article->getError() . "\n");
echo "article {$article->id}\n";
