<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Model\Config;

use Magento\Framework\App\Config\Value;

class Settings extends Value
{
    public function beforeSave()
    {
        if ($this->getData('field') === 'weekdays' && is_array($this->getValue())) {
            $value = $this->getValue();
            unset($value['__empty']);
            $this->setValue(implode(',', $value));
        }
        return parent::beforeSave();
    }
}
