<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Reminder;

use KramKit\DeliveryDate\Block\Reminder;
use KramKit\DeliveryDate\Controller\Reminder\Reply;
use KramKit\DeliveryDate\Model\Reminder\Access;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Response\HttpInterface;
use Magento\Framework\App\Response\RedirectInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplyControllerTest extends TestCase
{
    private const SESSION_KEY = 'testFormKeyValue';
    private const REPLY_CODE = '03abc 4defg 5hjkm 6npqr';
    private const REDIRECT_PATH = 'kramkitdelivery/reminder/index';
    private const REDIRECT_URL = 'https://store.example.test/kramkitdelivery/reminder/index/';

    #[DataProvider('submissions')]
    public function testPostRedirectsWithPrivateFeedback(
        array $post,
        bool $validFormKey,
        bool $callsAccess,
        bool $accepted,
        string $message
    ): void {
        $request = $this->createMock(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->method('isXmlHttpRequest')->willReturn(true);
        $request->method('getPostValue')->willReturnCallback(static fn ($name) => $post[$name] ?? null);
        $request->expects(self::never())->method('getParam');

        $formKey = $this->createStub(FormKey::class);
        $formKey->method('isPresent')->willReturn(true);
        $formKey->method('getFormKey')->willReturn(self::SESSION_KEY);
        $access = $this->createMock(Access::class);
        $stores = $this->createMock(StoreManagerInterface::class);
        if ($callsAccess) {
            $store = $this->createStub(StoreInterface::class);
            $store->method('getId')->willReturn(7);
            $stores->expects(self::once())->method('getStore')->with()->willReturn($store);
            $call = $access->expects(self::once())->method('reply')->with(7, self::REPLY_CODE, $post['choice']);
            if (!$accepted) {
                $call->willThrowException(new LocalizedException(__(self::REPLY_CODE)));
            }
        } else {
            $stores->expects(self::never())->method('getStore');
            $access->expects(self::never())->method('reply');
        }

        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($accepted ? self::once() : self::never())->method('addSuccessMessage')
            ->with(self::callback(static fn ($phrase) => (string)$phrase === $message), Reminder::MESSAGE_GROUP);
        $messages->expects($accepted ? self::never() : self::once())->method('addErrorMessage')
            ->with(self::callback(static fn ($phrase) => (string)$phrase === $message), Reminder::MESSAGE_GROUP);

        $action = new Reply($request, $formKey, $this->redirectFactory(), $messages, $stores, $access);
        self::assertSame($validFormKey, $action->validateForCsrf($request));
        $result = $validFormKey ? $action->execute() : $action->createCsrfValidationException($request)->getReplaceResult();
        $response = $this->createMock(HttpInterface::class);
        $response->expects(self::once())->method('setRedirect')->with(self::REDIRECT_URL, 303);
        $response->method('setHeader')->willReturnCallback(static function ($name, $value, $replace) use ($response) {
            self::assertTrue($replace);
            self::assertSame([
                'Cache-Control' => 'private, no-store, max-age=0',
                'Referrer-Policy' => 'no-referrer',
                'X-Robots-Tag' => 'noindex, nofollow',
            ][$name], $value);
            return $response;
        });
        $result->renderResult($response);
    }

    public static function submissions(): iterable
    {
        $code = ['form_key' => self::SESSION_KEY, 'code' => self::REPLY_CODE, 'store_id' => '42'];
        $error = 'We could not accept your reply. Check the code and deadline in your latest delivery reminder, or contact the store.';
        $reload = 'This form has expired. Enter your code and choose a reply again.';
        yield 'confirm available' => [$code + ['choice' => 'confirmed'], true, true, true, 'The store received your reply.'];
        yield 'request contact' => [$code + ['choice' => 'help'], true, true, true, 'The store received your reply.'];
        yield 'unusable code' => [$code + ['choice' => 'help'], true, true, false, $error];
        yield 'no selected choice' => [$code, true, false, false, $error];
        yield 'unrecognized choice' => [$code + ['choice' => 'reschedule'], true, false, false, $error];
        yield 'non-string code' => [['code' => [self::REPLY_CODE]] + $code + ['choice' => 'help'], true, false, false, $error];
        yield 'AJAX missing form key' => [['code' => self::REPLY_CODE, 'choice' => 'help'], false, false, false, $reload];
        yield 'AJAX wrong form key' => [['form_key' => 'wrong'] + $code + ['choice' => 'help'], false, false, false, $reload];
    }

    private function redirectFactory(): RedirectFactory
    {
        $redirectHelper = $this->createStub(RedirectInterface::class);
        $redirectHelper->method('updatePathParams')->willReturnArgument(0);
        $urls = $this->createMock(UrlInterface::class);
        $urls->expects(self::once())->method('getUrl')->with(self::REDIRECT_PATH, [
            '_nosid' => true,
            '_secure' => true,
            '_scope_to_url' => true,
        ])->willReturn(self::REDIRECT_URL);
        $factory = $this->createStub(RedirectFactory::class);
        $factory->method('create')->willReturn(new Redirect($redirectHelper, $urls));
        return $factory;
    }
}
