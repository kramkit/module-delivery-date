<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Reminder;

use KramKit\DeliveryDate\Block\Reminder;
use KramKit\DeliveryDate\Model\Reminder\Access;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Encryption\Helper\Security;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

class Reply implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly FormKey $formKey,
        private readonly RedirectFactory $redirects,
        private readonly ManagerInterface $messages,
        private readonly StoreManagerInterface $stores,
        private readonly Access $access
    ) {
    }

    public function validateForCsrf(RequestInterface $request): bool
    {
        if (!$request instanceof Http || !$request->isPost()) {
            return false;
        }
        $key = $request->getPostValue('form_key');
        return is_string($key) && $key !== '' && $this->formKey->isPresent()
            && Security::compareStrings($this->formKey->getFormKey(), $key);
    }

    public function createCsrfValidationException(RequestInterface $request): InvalidRequestException
    {
        $this->showFormError();
        return new InvalidRequestException($this->redirect());
    }

    public function execute(): Redirect
    {
        if (!$this->validateForCsrf($this->request)) {
            $this->showFormError();
            return $this->redirect();
        }

        $code = $this->request->getPostValue('code');
        $choice = $this->request->getPostValue('choice');
        if (!is_string($code) || !in_array($choice, ['confirmed', 'help'], true)) {
            $this->showReplyError();
            return $this->redirect();
        }

        try {
            $this->access->reply((int)$this->stores->getStore()->getId(), $code, $choice);
        } catch (LocalizedException) {
            $this->showReplyError();
            return $this->redirect();
        } catch (\Throwable) {
            $this->messages->addErrorMessage(
                __('We could not send your reply right now. Try again or contact the store.'),
                Reminder::MESSAGE_GROUP
            );
            return $this->redirect();
        }

        $this->messages->addSuccessMessage(__('The store received your reply.'), Reminder::MESSAGE_GROUP);
        return $this->redirect();
    }

    private function showReplyError(): void
    {
        $this->messages->addErrorMessage(
            __('We could not accept your reply. Check the code and deadline in your latest delivery reminder, or contact the store.'),
            Reminder::MESSAGE_GROUP
        );
    }

    private function showFormError(): void
    {
        $this->messages->addErrorMessage(
            __('This form has expired. Enter your code and choose a reply again.'),
            Reminder::MESSAGE_GROUP
        );
    }

    private function redirect(): Redirect
    {
        return $this->redirects->create()
            ->setPath('kramkitdelivery/reminder/index', [
                '_nosid' => true,
                '_secure' => true,
                '_scope_to_url' => true,
            ])
            ->setHttpResponseCode(303)
            ->setHeader('Cache-Control', 'private, no-store, max-age=0', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true)
            ->setHeader('X-Robots-Tag', 'noindex, nofollow', true);
    }
}
