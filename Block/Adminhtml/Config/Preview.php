<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block\Adminhtml\Config;

use KramKit\DeliveryDate\Model\Preview\Stores;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Model\Customer\Source\Group;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\SecureHtmlRenderer;

class Preview extends Field
{
    protected $_template = 'KramKit_DeliveryDate::config/preview.phtml';

    public function __construct(
        Context $context,
        private readonly Stores $stores,
        private readonly Group $groups,
        array $data = [],
        ?SecureHtmlRenderer $secureRenderer = null
    ) {
        parent::__construct($context, $data, $secureRenderer);
    }

    public function render(AbstractElement $element): string
    {
        $scope = (string)$element->getScope();
        $scopeId = (int)$element->getScopeId();
        $previewUrl = $this->getUrl('kramkit_deliverydate/preview/index', [
            '_query' => ['editing_scope' => $scope, 'editing_scope_id' => $scopeId, 'isAjax' => 'true'],
        ]);

        $this->assign('storeOptions', $this->stores->options($scope, $scopeId));
        $groups = [];
        foreach ($this->groups->toOptionArray() as $group) {
            if ((int)$group['value'] !== GroupInterface::CUST_GROUP_ALL) {
                $groups[(int)$group['value']] = $group['label'];
            }
        }
        ksort($groups);
        $this->assign('customerGroups', $groups);
        $this->assign('previewUrl', $previewUrl);
        $this->assign('heading', $element->getLabel());
        $columns = $this->_isInheritCheckboxRequired($element) ? 4 : 3;

        return $this->_decorateRowHtml(
            $element,
            '<td colspan="' . $columns . '" class="kk-delivery-preview-cell">' . $this->_toHtml() . '</td>'
        );
    }
}
