<?php

declare(strict_types=1);

namespace KramKit\DeliveryDate\Controller\Estimate;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use KramKit\DeliveryDate\Model\Availability;
use KramKit\DeliveryDate\Model\Config;
use KramKit\DeliveryDate\Model\EstimateQuantity;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type;
use Magento\Checkout\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Directory\Helper\Data as Directory;
use Magento\Directory\Model\AllowedCountries;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Index implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly ResultFactory $results,
        private readonly StoreManagerInterface $stores,
        private readonly Session $session,
        private readonly ProductRepositoryInterface $products,
        private readonly ProductHelper $catalog,
        private readonly Directory $directory,
        private readonly AllowedCountries $countries,
        private readonly ResolverInterface $locale,
        private readonly Config $config,
        private readonly Availability $availability,
        private readonly LoggerInterface $logger,
        private readonly CustomerSession $customerSession
    ) {
    }

    public function execute(): Json
    {
        /** @var Json $result */
        $result = $this->results->create(ResultFactory::TYPE_JSON);
        $result->setHeader('Cache-Control', 'private, no-store', true);
        if (!is_string($this->request->getParam('form_key')) || !$this->formKey->validate($this->request)) {
            return $result->setHttpResponseCode(403)->setData([
                'message' => (string)__('Reload the page before checking delivery again.'),
            ]);
        }

        try {
            $store = $this->stores->getStore();
            $storeId = (int)$store->getId();
            $method = $this->config->operation($storeId, 'estimate_method');
            if (!$this->config->eligible($storeId, $method)) {
                return $result->setData(['enabled' => false]);
            }
            $scope = $this->request->getPostValue('scope');
            if ($scope === 'cart') {
                $context = $this->cartContext($storeId);
            } elseif ($scope === 'product') {
                $context = $this->productContext($storeId, (int)$store->getWebsiteId());
            } else {
                return $result->setHttpResponseCode(400)->setData([
                    'message' => (string)__('Reload the page before checking delivery again.'),
                ]);
            }
            if ($context === null) {
                return $result->setData(['enabled' => false]);
            }

            [$country, $postcode, $skus, $workload, $groupId, $quoteId] = $context;
            $incomplete = $country === '' || ($postcode === '' && !$this->directory->isZipCodeOptional($country));
            $schedule = $this->config->schedule($storeId, $method, $country, $postcode, $skus, $groupId);
            $date = $this->availability->firstDate($storeId, $schedule, $workload, $quoteId);
            if ($date !== null) {
                return $result->setData([
                    'enabled' => true,
                    'date' => $date,
                    'label' => $this->label($date),
                    'destinationIncomplete' => $incomplete,
                ]);
            }
            return $result->setData(['enabled' => true, 'date' => null, 'destinationIncomplete' => $incomplete]);
        } catch (NoSuchEntityException) {
            return $result->setData(['enabled' => false]);
        } catch (LocalizedException $exception) {
            return $result->setHttpResponseCode(422)->setData(['message' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            $this->logger->error('Delivery estimate failed.', ['type' => $exception::class]);
            return $result->setHttpResponseCode(503)->setData([
                'message' => (string)__('Delivery estimates are temporarily unavailable.'),
            ]);
        }
    }

    /** @return array{string,string,list<string>,?\KramKit\DeliveryDate\Model\Workload,int,?int}|null */
    private function cartContext(int $storeId): ?array
    {
        $quote = $this->session->getQuote();
        if (!$quote->getId() || !$quote->getIsActive() || (int)$quote->getStoreId() !== $storeId
            || $quote->isVirtual() || $quote->getIsMultiShipping()
        ) {
            return null;
        }
        $skus = $this->config->physicalSkus($quote->getAllItems());
        if ($skus === []) {
            return null;
        }
        $address = $quote->getShippingAddress();
        $country = strtoupper(trim((string)$address->getCountryId()));
        $postcode = trim((string)$address->getPostcode());
        return [
            $country, $postcode, $skus, $this->config->workload($storeId)?->forQuote($quote),
            (int)$quote->getCustomerGroupId(), (int)$quote->getId(),
        ];
    }

    /** @return array{string,string,list<string>,?\KramKit\DeliveryDate\Model\Workload,int,?int}|null */
    private function productContext(int $storeId, int $websiteId): ?array
    {
        $id = filter_var($this->request->getPostValue('product'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return null;
        }
        $product = $this->products->getById($id, false, $storeId);
        if (!$product instanceof Product || !$this->catalog->canShow($product)
            || !in_array($websiteId, array_map('intval', $product->getWebsiteIds()), true) || $product->isVirtual()
        ) {
            return null;
        }

        $country = $this->request->getPostValue('country', '');
        $postcode = $this->request->getPostValue('postcode', '');
        if (!is_string($country) || !is_string($postcode) || strlen($country) > 2 || strlen($postcode) > 96) {
            throw new LocalizedException(__('Enter a valid country and postal code.'));
        }
        $country = strtoupper(trim($country));
        $postcode = trim($postcode);
        if ($country !== '' && !in_array($country, $this->countries->getAllowedCountries(ScopeInterface::SCOPE_STORE, $storeId), true)) {
            throw new LocalizedException(__('Choose a country served by this store.'));
        }
        if ($postcode !== '' && ($country === '' || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .-]{0,23}$/uD', $postcode))) {
            throw new LocalizedException(__('Choose a country and enter a valid postal code.'));
        }
        $load = $this->config->workload($storeId);
        if ($product->isComposite() && ($load || $this->config->operation($storeId, 'item_schedules') !== '')) {
            return null;
        }
        $qty = EstimateQuantity::parse($this->request->getPostValue('qty', '1'));
        if ($qty !== '1' && $product->getTypeId() !== Type::TYPE_SIMPLE) {
            throw new LocalizedException(__('Check quantities for this product in your cart.'));
        }

        return [
            $country, $postcode, [(string)$product->getSku()], $load?->forProduct($product, $qty),
            (int)$this->customerSession->getCustomerGroupId(), null,
        ];
    }

    private function label(string $date): string
    {
        $zone = new DateTimeZone('UTC');
        $formatter = new IntlDateFormatter($this->locale->getLocale(), IntlDateFormatter::LONG, IntlDateFormatter::NONE, $zone);
        return $formatter->format(new DateTimeImmutable($date, $zone)) ?: $date;
    }
}
