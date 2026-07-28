<?php
/**
 * @author Improntus Dev Team
 * @copyright Copyright (c) 2024 Improntus (http://www.improntus.com)
 */

namespace Improntus\Uber\Block\Adminhtml\Button\Waypoint;

use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\Control\ButtonProviderInterface;

class Delete implements ButtonProviderInterface
{
    /**
     * @var Registry
     */
    private $registry;

    /**
     * @var UrlInterface
     */
    private $url;

    /**
     * @var FormKey
     */
    private $formKey;

    /**
     * @param Registry $registry
     * @param UrlInterface $url
     * @param FormKey $formKey
     */
    public function __construct(Registry $registry, UrlInterface $url, FormKey $formKey)
    {
        $this->registry = $registry;
        $this->url = $url;
        $this->formKey = $formKey;
    }

    /**
     * @return array
     */
    public function getButtonData()
    {
        $data = [];
        // Add Delete Button?
        if ($this->getWaypointId()) {
            $data = [
                'label' => __('Delete Waypoint'),
                'class' => 'delete',
                // Delete controller is POST-only (CSRF): confirm, then submit a form with the form key
                'on_click' => "if (window.confirm('" . __('Are you sure you want to do this?') . "')) {"
                    . "var f=document.createElement('form');f.method='POST';f.action='{$this->getDeleteUrl()}';"
                    . "var k=document.createElement('input');k.type='hidden';k.name='form_key';k.value='{$this->formKey->getFormKey()}';"
                    . "f.appendChild(k);document.body.appendChild(f);f.submit();} return false;",
                'sort_order' => 50,
            ];
        }
        return $data;
    }

    /**
     * @return mixed|null
     */
    private function getWaypoint()
    {
        return $this->registry->registry('waypoint');
    }

    /**
     * @return int|null
     */
    private function getWaypointId()
    {
        $waypoint = $this->getWaypoint();
        return ($waypoint) ? $waypoint->getId() : null;
    }

    /**
     * @return string
     */
    public function getDeleteUrl()
    {
        return $this->url->getUrl(
            '*/*/delete',
            [
                'waypoint_id' => $this->getWaypointId()
            ]
        );
    }
}
