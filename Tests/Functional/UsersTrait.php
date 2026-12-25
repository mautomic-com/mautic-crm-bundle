<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Tests\Functional;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use Symfony\Component\Finder\Finder;

/**
 * Users who aren't administrators, for functional tests.
 */
trait UsersTrait
{
    protected const OWN = [
        'mautomic_crm:deals' => ['viewown', 'editown', 'create', 'deleteown'],
        'mautomic_crm:tasks' => ['viewown', 'editown', 'create', 'deleteown'],
        'mautomic_crm:notes' => ['viewown', 'editown', 'create', 'deleteown'],
    ];

    /**
     * @param array<string, string[]> $permissions
     */
    private function createUser(string $name, array $permissions = []): User
    {
        $role = new Role();
        $role->setName($name);
        $role->setIsAdmin(false);
        $this->em->persist($role);

        $user = new User();
        $user->setFirstName(ucfirst($name));
        $user->setLastName('Test');
        $user->setUsername($name);
        $user->setEmail($name.'@example.com');
        $user->setPassword('unused-in-this-test');
        $user->setRole($role);
        $this->em->persist($user);

        if ([] !== $permissions) {
            static::getContainer()->get(RoleModel::class)->setRolePermissions($role, $permissions);
        }
        $this->em->flush();

        return $user;
    }

    private function loginAs(User $user): void
    {
        $this->logoutUser();
        $user = $this->em->find(User::class, $user->getId());
        $this->loginUser($user);

        // Unlike in a real request, services live on in the test and would remember the previous user
        $container = static::getContainer();
        (new \ReflectionProperty(CorePermissions::class, 'grantedPermissions'))->setValue($container->get(CorePermissions::class), []);
        foreach (Finder::create()->files()->in(__DIR__.'/../../Controller')->depth(0)->name('*Controller.php') as $file) {
            $controller = 'MauticPlugin\\MautomicCrmBundle\\Controller\\'.$file->getBasename('.php');
            if ($container->has($controller) && is_a($controller, CommonController::class, true)) {
                (new \ReflectionProperty(CommonController::class, 'user'))->setValue($container->get($controller), $user);
            }
        }
    }
}
