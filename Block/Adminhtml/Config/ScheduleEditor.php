<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block\Adminhtml\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

class ScheduleEditor extends Field
{
    protected function _getElementHtml(AbstractElement $element): string
    {
        $field = $element->getFieldConfig()['id'];
        $template = match ($field) {
            'slots' => 'windows.phtml',
            'special_dates' => 'special-dates.phtml',
            default => 'blackouts.phtml',
        };
        $this->setTemplate('KramKit_DeliveryDate::config/' . $template);
        $this->assign('sourceHtml', $element->getElementHtml());

        return $this->_toHtml();
    }
}
