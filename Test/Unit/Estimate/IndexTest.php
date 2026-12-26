<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Test\Unit\Estimate;

use KramKit\DeliveryDate\Controller\Estimate\Index;
use KramKit\DeliveryDate\Model\Availability;
use KramKit\DeliveryDate\Model\Calendar\Schedule;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\Load\Policy;
use KramKit\DeliveryDate\Model\Workload;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type;
use Magento\Checkout\Model\Session;
use Magento\Directory\Helper\Data as Directory;
use Magento\Directory\Model\AllowedCountries;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Item;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class IndexTest extends TestCase
{
    public function testCartUsesActualSessionQuoteAndCurrentAddressWithoutExposingThem(): void
    {
        $session = $this->createMock(Session::class);
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::never())->method('getById');
        $quote = $this->createStub(Quote::class);
        $address = $this->createStub(Address::class);
        $address->method('getCountryId')->willReturn('NL');
        $address->method('getPostcode')->willReturn('1012 AB');
        $quote->method('getShippingAddress')->willReturn($address);
        $quote->method('getIsActive')->willReturn(true);
        $quote->method('getId')->willReturn(123);
        $quote->method('getStoreId')->willReturn(7);
        $quote->method('getCustomerGroupId')->willReturn(3);
        $items = [$this->createStub(Item::class)];
        $quote->method('getAllItems')->willReturn($items);
        $session->expects(self::once())->method('getQuote')->willReturn($quote);
        $config = $this->config();
        $config->expects(self::once())->method('physicalSkus')->with($items)->willReturn(['SOFA-1', 'TOP-2']);
        $schedule = $this->schedule();
        $config->expects(self::once())->method('schedule')->with(7, 'local_standard', 'NL', '1012 AB', ['SOFA-1', 'TOP-2'], 3)
            ->willReturn($schedule);
        $availability = $this->createMock(Availability::class);
        $availability->expects(self::once())->method('firstDate')->with(7, $schedule, null, 123)
            ->willReturn('2028-04-22');
        $response = $this->response([
            'enabled' => true, 'date' => '2028-04-22', 'label' => 'April 22, 2028', 'destinationIncomplete' => false,
        ]);
        $controller = $this->controller(
            ['scope' => 'cart', 'quote_id' => '444', 'country' => 'US', 'postcode' => '12345', 'method' => 'forged', 'qty' => '500', 'group' => 9],
            $response,
            $session,
            $products,
            $config,
            $availability
        );
        self::assertSame($response, $controller->execute());
    }

    #[DataProvider('productDestinations')]
    public function testProductUsesOnlyTheCurrentWebsiteProductAndQualifiesAnIncompleteDestination(
        string $country,
        string $postcode,
        bool $incomplete
    ): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::never())->method('getQuote');
        $product = $this->createStub(Product::class);
        $product->method('getWebsiteIds')->willReturn(['4']);
        $product->method('getSku')->willReturn('TABLE-10');
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::once())->method('getById')->with(47, false, 7)->willReturn($product);
        $config = $this->config();
        $schedule = $this->schedule();
        $config->expects(self::once())->method('schedule')->with(7, 'local_standard', $country, $postcode, ['TABLE-10'])
            ->willReturn($schedule);
        $availability = $this->createStub(Availability::class);
        $availability->method('firstDate')->willReturn(null);
        $response = $this->response(['enabled' => true, 'date' => null, 'destinationIncomplete' => $incomplete]);
        $controller = $this->controller(
            ['scope' => 'product', 'product' => '47', 'country' => $country, 'postcode' => $postcode],
            $response, $session, $products, $config, $availability
        );
        self::assertSame($response, $controller->execute());
    }

    public static function productDestinations(): iterable
    {
        yield 'entered destination' => ['NL', '1012 AB', false];
        yield 'no destination' => ['', '', true];
    }

    public function testQuantityUsesAuthorizedCatalogWeightAndSkuForWorkload(): void
    {
        $products = $this->productsForEstimate();
        $config = $this->config();
        $schedule = $this->schedule();
        $config->expects(self::once())->method('schedule')->with(7, 'local_standard', '', '', ['TABLE-10'], 2)
            ->willReturn($schedule);
        $config->method('workload')->willReturn($this->workload());
        $availability = $this->createMock(Availability::class);
        $availability->expects(self::once())->method('firstDate')->with(
            7,
            $schedule,
            self::callback(static fn (Workload $load): bool => $load->demand->mass === 7_500_000_000_000
                && $load->demand->minutes === 17)
        )->willReturn(null);

        $response = $this->response(['enabled' => true, 'date' => null, 'destinationIncomplete' => true]);
        $controller = $this->controller(
            ['scope' => 'product', 'product' => '47', 'qty' => '3', 'sku' => 'OTHER', 'weight' => '1', 'price' => '0', 'group' => '1'],
            $response,
            $this->createStub(Session::class),
            $products,
            $config,
            $availability
        );

        self::assertSame($response, $controller->execute());
    }

    #[DataProvider('invalidQuantities')]
    public function testInvalidQuantityCannotReachAvailability(mixed $quantity): void
    {
        $config = $this->config();
        $config->expects(self::never())->method('schedule');
        $response = $this->response(['message' => 'Enter a whole quantity between 1 and 100000.']);
        $response->expects(self::once())->method('setHttpResponseCode')->with(422)->willReturnSelf();
        $availability = $this->createMock(Availability::class);
        $availability->expects(self::never())->method('firstDate');

        $controller = $this->controller(
            ['scope' => 'product', 'product' => '47', 'qty' => $quantity],
            $response,
            $this->createStub(Session::class),
            $this->productsForEstimate(),
            $config,
            $availability
        );

        self::assertSame($response, $controller->execute());
    }

    public static function invalidQuantities(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-2'];
        yield 'fractional' => ['1.5'];
        yield 'empty' => [''];
        yield 'excessive' => ['100001'];
        yield 'overflow' => ['9999999999999'];
        yield 'scientific notation' => ['2e2'];
        yield 'array' => [['2']];
    }

    public function testCompositeProductHasNoEstimateWhenWorkloadApplies(): void
    {
        $config = $this->config();
        $config->expects(self::never())->method('schedule');
        $config->method('workload')->willReturn($this->workload());
        $availability = $this->createMock(Availability::class);
        $availability->expects(self::never())->method('firstDate');
        $response = $this->response(['enabled' => false]);

        $controller = $this->controller(
            ['scope' => 'product', 'product' => '47', 'qty' => '3'],
            $response,
            $this->createStub(Session::class),
            $this->productsForEstimate(true),
            $config,
            $availability
        );

        self::assertSame($response, $controller->execute());
    }

    public function testInvalidFormKeyBlocksCartAndCatalogAccess(): void
    {
        $session = $this->createMock(Session::class);
        $session->expects(self::never())->method('getQuote');
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::never())->method('getById');
        $response = $this->response(['message' => 'Reload the page before checking delivery again.']);
        $response->expects(self::once())->method('setHttpResponseCode')->with(403)->willReturnSelf();
        $controller = $this->controller(
            ['scope' => 'cart'], $response, $session, $products, $this->createStub(Config::class),
            $this->createStub(Availability::class), false
        );
        self::assertSame($response, $controller->execute());
    }

    private function config(): Config
    {
        $config = $this->createMock(Config::class);
        $config->expects(self::once())->method('operation')->with(7, 'estimate_method')->willReturn('local_standard');
        $config->expects(self::once())->method('eligible')->with(7, 'local_standard')->willReturn(true);
        return $config;
    }

    private function productsForEstimate(bool $composite = false): ProductRepositoryInterface
    {
        $product = $this->createStub(Product::class);
        $product->method('isComposite')->willReturn($composite);
        $product->method('getTypeId')->willReturn($composite ? Type::TYPE_BUNDLE : Type::TYPE_SIMPLE);
        $product->method('getWebsiteIds')->willReturn(['4']);
        $product->method('getSku')->willReturn('TABLE-10');
        $product->method('getWeight')->willReturn('2.5');
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->expects(self::once())->method('getById')->with(47, false, 7)->willReturn($product);
        return $products;
    }

    private function workload(): Workload
    {
        return new Workload(new Policy('day|10|30', "*|5\nTABLE-10|4"), 'kgs');
    }

    private function schedule(): Schedule
    {
        return Schedule::fromArray([
            'weekdays' => '1,2,3,4,5,6,7', 'blackouts' => '', 'slots' => '', 'lead_days' => 0,
            'horizon' => 7, 'cutoff' => '', 'day_limit' => 0,
        ]);
    }

    private function response(array $payload): Json
    {
        $response = $this->createMock(Json::class);
        $response->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true)->willReturnSelf();
        $response->expects(self::once())->method('setData')->with($payload)->willReturnSelf();
        return $response;
    }

    private function controller(
        array $data,
        Json $response,
        Session $session,
        ProductRepositoryInterface $products,
        Config $config,
        Availability $availability,
        bool $validFormKey = true
    ): Index {
        $request = $this->createStub(Http::class);
        $request->method('getPostValue')->willReturnCallback(static fn (string $name, mixed $default = null) => $data[$name] ?? $default);
        $request->method('getParam')->willReturn('form-key');
        $key = $this->createStub(Validator::class);
        $key->method('validate')->willReturn($validFormKey);
        $results = $this->createStub(ResultFactory::class);
        $results->method('create')->willReturn($response);
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(7);
        $store->method('getWebsiteId')->willReturn(4);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $catalog = $this->createStub(ProductHelper::class);
        $catalog->method('canShow')->willReturn(true);
        $countries = $this->createStub(AllowedCountries::class);
        $countries->method('getAllowedCountries')->willReturn(['NL' => 'NL']);
        $locale = $this->createStub(ResolverInterface::class);
        $locale->method('getLocale')->willReturn('en_US');
        $customer = $this->createStub(\Magento\Customer\Model\Session::class);
        $customer->method('getCustomerGroupId')->willReturn(2);
        return new Index(
            $request, $key, $results, $stores, $session, $products, $catalog, $this->createStub(Directory::class),
            $countries, $locale, $config, $availability, $this->createStub(LoggerInterface::class), $customer
        );
    }
}
