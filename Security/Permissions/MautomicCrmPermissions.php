<?php

declare(strict_types=1);

namespace MauticPlugin\MautomicCrmBundle\Security\Permissions;

use Mautic\CoreBundle\Security\Permissions\AbstractPermissions;
use Symfony\Component\Form\FormBuilderInterface;

class MautomicCrmPermissions extends AbstractPermissions
{
    /**
     * @param array<string, mixed> $params
     */
    public function __construct(array $params)
    {
        parent::__construct($params);
        $this->addStandardPermissions(['pipelines']);
        $this->addExtendedPermissions(['deals']);
        $this->addExtendedPermissions(['tasks']);
        $this->addExtendedPermissions(['notes']);
        $this->addStandardPermissions(['settings'], false);
        $this->addCustomPermission('export', ['enable' => 1024]);
        $this->addCustomPermission('goals', ['enable' => 1024]);
        $this->addCustomPermission('inbox', ['enable' => 1024]);
    }

    public function getName(): string
    {
        return 'mautomic_crm';
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $data
     */
    public function buildForm(FormBuilderInterface &$builder, array $options, array $data): void
    {
        $this->addStandardFormFields('mautomic_crm', 'pipelines', $builder, $data);
        $this->addExtendedFormFields('mautomic_crm', 'deals', $builder, $data);
        $this->addExtendedFormFields('mautomic_crm', 'tasks', $builder, $data);
        $this->addExtendedFormFields('mautomic_crm', 'notes', $builder, $data);
        $this->addStandardFormFields('mautomic_crm', 'settings', $builder, $data, false);
        $this->addCustomFormFields('mautomic_crm', 'export', $builder, 'mautic.mautomic_crm.permissions.export', ['mautic.core.permissions.enable' => 'enable'], $data);
        $this->addCustomFormFields('mautomic_crm', 'goals', $builder, 'mautic.mautomic_crm.permissions.goals', ['mautic.core.permissions.enable' => 'enable'], $data);
        $this->addCustomFormFields('mautomic_crm', 'inbox', $builder, 'mautic.mautomic_crm.permissions.inbox', ['mautic.core.permissions.enable' => 'enable'], $data);
    }
}
