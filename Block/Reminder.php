<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Block;

use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\View\Element\Template;

class Reminder extends Template
{
    public const MESSAGE_GROUP = 'kramkit_delivery_reminder';

    public function __construct(
        Template\Context $context,
        private readonly ManagerInterface $messages,
        private readonly ResolverInterface $locale,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function language(): string
    {
        return str_replace('_', '-', $this->locale->getLocale());
    }

    public function replyUrl(): string
    {
        return $this->getUrl('kramkitdelivery/reminder/reply', [
            '_nosid' => true,
            '_secure' => true,
            '_scope_to_url' => true,
        ]);
    }

    public function latestMessage(): ?MessageInterface
    {
        return $this->messages->getMessages(true, self::MESSAGE_GROUP)->getLastAddedMessage();
    }
}
