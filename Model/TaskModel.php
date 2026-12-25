<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Model;

use Mautic\CoreBundle\Model\FormModel;
use Mautic\CoreBundle\Model\GlobalSearchInterface;
use MauticPlugin\MautomicCrmBundle\Entity\Task;
use MauticPlugin\MautomicCrmBundle\Entity\TaskRepository;
use MauticPlugin\MautomicCrmBundle\Form\Type\TaskType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<Task>
 */
class TaskModel extends FormModel implements GlobalSearchInterface
{
    private TaskRepository $taskRepository;

    #[Required]
    public function autowireTaskModel(
        TaskRepository $taskRepository,
    ): void {
        $this->taskRepository = $taskRepository;
    }

    public function getActionRouteBase(): string
    {
        return 'mautomic_crm_task';
    }

    public function getPermissionBase(): string
    {
        return 'mautomic_crm:tasks';
    }

    public function getRepository(): TaskRepository
    {
        return $this->taskRepository;
    }

    public function getEntity($id = null): ?Task
    {
        if (null === $id) {
            $task = new Task();
            $task->setOwner($this->userHelper->getUser());

            return $task;
        }

        return parent::getEntity($id);
    }

    /**
     * @param Task $entity
     */
    public function saveEntity($entity, $unlock = true): void
    {
        if ($entity instanceof Task) {
            $entity->updateCompletion(new \DateTime(), $this->userHelper->getUser());
        }

        parent::saveEntity($entity, $unlock);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function createForm($entity, FormFactoryInterface $formFactory, $action = null, $options = []): \Symfony\Component\Form\FormInterface
    {
        if (!$entity instanceof Task) {
            throw new MethodNotAllowedHttpException(['Task']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $formFactory->create(TaskType::class, $entity, $options);
    }

    protected function dispatchEvent($action, &$entity, $isNew = false, ?\Symfony\Contracts\EventDispatcher\Event $event = null): ?\Symfony\Contracts\EventDispatcher\Event
    {
        return null;
    }
}
