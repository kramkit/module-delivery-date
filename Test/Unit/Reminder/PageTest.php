<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Reminder;

use DOMDocument;
use DOMXPath;
use KramKit\DeliveryDate\Block\Reminder;
use Magento\Framework\Escaper;
use Magento\Framework\Message\Error;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\Message\Success;
use PHPUnit\Framework\TestCase;

final class PageTest extends TestCase
{
    public function testFormHasAnEmptyCodeAndRequiresAnExplicitChoice(): void
    {
        $page = $this->render(null);
        self::assertEquals(1, $page->evaluate('count(//form[@method="post" and @action="/kramkitdelivery/reminder/reply/"])'));
        self::assertEquals(1, $page->evaluate('count(//form//input[@name="form_key"])'));
        self::assertEquals(1, $page->evaluate('count(//input[@name="code" and @required and not(@value)])'));
        self::assertEquals(2, $page->evaluate('count(//fieldset//input[@name="choice" and @required and not(@checked)])'));
        self::assertEquals(0, $page->evaluate('count(//script)'));
        self::assertStringContainsString('deadline', $page->evaluate('string(//header)'));
    }

    public function testFeedbackIsEscapedAndSuccessReplacesTheForm(): void
    {
        $success = $this->render(new Success('The store received your reply.'));
        self::assertStringContainsString('The store received your reply.', $success->evaluate('string(//*[@role="status"])'));
        self::assertEquals(0, $success->evaluate('count(//form)'));

        $error = $this->render(new Error('Check <b>the code</b> in your latest reminder.'));
        self::assertStringContainsString('Check <b>the code</b>', $error->evaluate('string(//*[@role="alert"])'));
        self::assertEquals(0, $error->evaluate('count(//*[@role="alert"]//b)'));
        self::assertEquals(1, $error->evaluate('count(//form)'));
    }

    private function render(?MessageInterface $message): DOMXPath
    {
        $block = $this->createStub(Reminder::class);
        $block->method('latestMessage')->willReturn($message);
        $block->method('language')->willReturn('en-US');
        $block->method('replyUrl')->willReturn('/kramkitdelivery/reminder/reply/');
        $block->method('getViewFileUrl')->willReturn('/static/reminder.css');
        $block->method('getChildHtml')->willReturn('<input name="form_key" type="hidden" value="key">');
        $escaper = $this->getMockBuilder(Escaper::class)->onlyMethods(['escapeHtmlAttr', 'escapeUrl'])->getMock();
        $escaper->expects(self::once())->method('escapeHtmlAttr')->with('en-US')->willReturn('en-US');
        $escaper->method('escapeUrl')->willReturnArgument(0);

        ob_start();
        try {
            include dirname(__DIR__, 3) . '/view/frontend/templates/reminder.phtml';
            $html = (string)ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $doc = new DOMDocument();
        self::assertTrue($doc->loadHTML($html, LIBXML_NOERROR | LIBXML_NONET));
        return new DOMXPath($doc);
    }
}
