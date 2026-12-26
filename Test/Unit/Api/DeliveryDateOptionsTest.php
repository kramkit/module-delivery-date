<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Api;

use KramKit\DeliveryDate\Api\GuestDeliveryDateInterface;
use KramKit\DeliveryDate\Model\Api\DeliveryDateOptions;
use Magento\Framework\Api\AttributeTypeResolverInterface;
use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\Reflection\CustomAttributesProcessor;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Framework\Reflection\ExtensionAttributesProcessor;
use Magento\Framework\Reflection\FieldNamer;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Reflection\TypeCaster;
use Magento\Framework\Reflection\TypeProcessor;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class DeliveryDateOptionsTest extends TestCase
{
    public function testMagentoSerializesNestedArraysAndWhitelistsOutput(): void
    {
        $data = [
            'enabled' => true,
            'required' => false,
            'allowNote' => true,
            'timezone' => 'Europe/Paris',
            'days' => [
                ['date' => '2027-03-01', 'reason' => '', 'slots' => [['id' => '09:00-12:00', 'limit' => 12]]],
                ['date' => '2027-03-02', 'reason' => 'route', 'slots' => []],
            ],
            'selection' => [
                'date' => '2027-03-01', 'slot' => '09:00-12:00', 'note' => 'Entrée côté jardin', 'method' => 'flat_flat',
                'hold_seconds' => 87,
            ],
        ];
        $processor = $this->outputProcessor();
        $serialized = $processor->process(new DeliveryDateOptions($data), GuestDeliveryDateInterface::class, 'get');

        self::assertTrue($serialized['enabled']);
        self::assertFalse($serialized['required']);
        self::assertTrue($serialized['allow_note']);
        self::assertSame('Europe/Paris', $serialized['timezone']);
        self::assertSame([
            ['date' => '2027-03-01', 'reason' => '', 'slots' => [['id' => '09:00-12:00']]],
            ['date' => '2027-03-02', 'reason' => 'route', 'slots' => []],
        ], $serialized['days']);
        self::assertSame($data['selection'], $serialized['selection']);

        unset($data['selection']['hold_seconds']);
        $withoutHold = $processor->process(new DeliveryDateOptions($data), GuestDeliveryDateInterface::class, 'get');
        self::assertSame($data['selection'] + ['hold_seconds' => 0], $withoutHold['selection']);

        $data['selection'] = null;
        $cleared = $processor->process(new DeliveryDateOptions($data), GuestDeliveryDateInterface::class, 'get');
        self::assertArrayNotHasKey('selection', $cleared);
    }

    private function outputProcessor(): ServiceOutputProcessor
    {
        $cache = $this->createStub(FrontendInterface::class);
        $cache->method('load')->willReturn(false);
        $typeProcessor = new TypeProcessor();
        $methodsMap = new MethodsMap(
            $cache,
            $typeProcessor,
            $this->createStub(AttributeTypeResolverInterface::class),
            new FieldNamer()
        );
        $json = new Json();
        (new ReflectionProperty(MethodsMap::class, 'serializer'))->setValue($methodsMap, $json);
        $dataProcessor = new DataObjectProcessor(
            $methodsMap,
            new TypeCaster($json),
            new FieldNamer(),
            $this->createStub(CustomAttributesProcessor::class),
            $this->createStub(ExtensionAttributesProcessor::class)
        );
        return new ServiceOutputProcessor($dataProcessor, $methodsMap, $typeProcessor);
    }
}
