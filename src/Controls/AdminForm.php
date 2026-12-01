<?php

declare(strict_types=1);

namespace Admin\Controls;

use Admin\Administrator;
use Base\DB\Shop;
use Base\Entity\ShopEntity;
use Base\ShopsConfig;
use Forms\Container;
use Forms\Controls\UploadImage;
use Forms\LocaleContainer;
use Nette\Application\UI\Presenter;
use Nette\Caching\Cache;
use Nette\Forms\Controls\BaseControl;
use Nette\Forms\Controls\TextArea;
use Nette\Forms\Controls\TextBase;
use Nette\Forms\Controls\TextInput;
use Nette\Forms\Form;
use Nette\Http\FileUpload;
use Nette\Localization\Translator;
use Nette\NotImplementedException;
use Nette\Utils\Arrays;
use Nette\Utils\FileSystem;
use Nette\Utils\Html;
use Nette\Utils\Image;
use Pages\DB\IPageRepository;
use Pages\DB\Page;
use Pages\Router;
use StORM\DIConnection;
use StORM\Entity;
use StORM\Meta\Structure;

class AdminForm extends \Forms\Form
{
	use AjaxComponentsTrait;

	public ?string $entityName = null;

	private IPageRepository $pageRepository;

	private \StORM\DIConnection $storm;

	private Translator $translator;

	private Administrator $administrator;

	private ShopsConfig $shopsConfig;

	private Cache $cache;

	private bool $prettyPages = false;

	public function renderNoHeader(): void
	{
		$groups = $this->getGroups();
		\reset($groups)->setOption('label', null);

		$this->render();
	}
	
	/**
	 * @param string|null $containerName
	 * @return array<mixed>|null
	 */
	public function getChangedProperties(?string $containerName = null): ?array
	{
		if (!isset($this['_defaults']) || !$this['_defaults'] instanceof BaseControl) {
			throw new NotImplementedException('"_defaults" input is not set');
		}

		if (!$this['_defaults']->getValue()) {
			return null;
		}

		$entityValues = \json_decode($this['_defaults']->getValue(), true);

		if ($containerName) {
			$entityValues = $entityValues[$containerName];
		}

		if (!\is_array($entityValues)) {
			return null;
		}

		$properties = [];

		/** @var \Forms\Container $container */
		$container = $containerName ? $this[$containerName] : $this;

		$values = $container->getValues('array');

		foreach ($values as $name => $value) {
			/* @phpstan-ignore-next-line */
			if ($container[$name] instanceof Container && !$container[$name] instanceof LocaleContainer) {
				continue;
			}

			if (\is_scalar($value)) {
				if ($value !== $entityValues[$name]) {
					$properties[$name] = $name;
				}
			}

			if (\is_array($value) && isset($entityValues[$name]) && $diff = \array_merge(\array_diff($value, $entityValues[$name]), \array_diff($entityValues[$name], $value))) {
				if ($container[$name] instanceof LocaleContainer) {
					foreach (\array_keys($diff) as $mutation) {
						$properties[$name . $this->storm->getAvailableMutations()[$mutation]] = $name;
					}
				} else {
					$properties[$name] = $name;
				}
			}

			if (!($value instanceof FileUpload) || !$value->hasFile()) {
				continue;
			}

			$properties[$name] = $name;
		}

		return $properties;
	}

	public function setCache(Cache $cache): void
	{
		$this->cache = $cache;
	}

	public function setShopsConfig(ShopsConfig $shopsConfig): void
	{
		$this->shopsConfig = $shopsConfig;
	}

	public function setAdministrator(Administrator $administrator): void
	{
		$this->administrator = $administrator;
	}

	public function setPageRepository(IPageRepository $pageRepository): void
	{
		$this->pageRepository = $pageRepository;
	}

	public function setConnection(DIConnection $storm): void
	{
		$this->storm = $storm;
	}

	public function setAdminFormTranslator(Translator $translator): void
	{
		$this->translator = $translator;
	}

	public function setPrettyPages(bool $prettyPages): void
	{
		$this->prettyPages = $prettyPages;
	}

	public function setLogging(string $entityName): void
	{
		$this->entityName = $entityName;
	}

	public function getPrettyPages(): bool
	{
		return $this->prettyPages;
	}

	public function addSubmits(bool $stayPut = false, bool $continue = true): void
	{
		$this->addGroup();
		$this->addSubmit('submit', $this->translator->translate('admin.save', 'Uložit'));

		if ($continue) {
			$this->addSubmit('submitAndContinue', $this->translator->translate('admin.saveAndContinue', 'Uložit a pokračovat'));
		}

		if (!$stayPut) {
			return;
		}

		$this->addSubmit('submitAndNext', $this->translator->translate('admin.saveAndNext', 'Uložit a vložit další'));
	}

	/**
	 * @param callable(array<mixed> $values, \Base\DB\Shop|null $shop, string $containerIndex): void $callback
	 */
	public function syncPages(callable $callback): void
	{
		if (!$this->prettyPages) {
			return;
		}

		$values = $this->getValues('array');

		if (!isset($values['page'])) {
			return;
		}

		$pages = $values['page'];

		foreach ($pages as $index => $pageValues) {
			$shop = \explode('_', $index)[1] ?? null;
			$shopEntity = $this->shopsConfig->getAvailableShops()[$shop] ?? null;

			$callback($pageValues, $shopEntity, $index);
		}

		$this->cache->clean([Cache::Tags => [Router::CACHE_INDEX]]);
	}

	public function processRedirect(
		string $detailLink,
		?string $backLink = null,
		array $detailArguments = [],
		array $backLinkArguments = [],
		array $continueArguments = []
	): void {
		/** @var \Nette\Forms\Controls\Button $submitter */
		$submitter = $this->isSubmitted();
		$backLink = $backLink ?: $detailLink;

		if ($submitter->getName() === 'submit') {
			if ($this->getPresenter()->getParameter('backLink')) {
				$this->getPresenter()->restoreRequest($this->getPresenter()->getParameter('backLink'));
			}

			$this->getPresenter()->redirect($backLink, $backLinkArguments);
		} elseif ($submitter->getName() === 'submitAndContinue') {
			if ($this->getComponent(\Forms\Form::MUTATION_SELECTOR_NAME, false) instanceof BaseControl) {
				$selectedLang = $this->getComponent(\Forms\Form::MUTATION_SELECTOR_NAME, false)->getValue();
				$detailArguments['selectedLang'] = $selectedLang;
			}

			$this->getPresenter()->redirect($detailLink, $detailArguments);
		} elseif ($submitter->getName() === 'submitAndNext') {
			$this->getPresenter()->redirect('this', $continueArguments);
		}
	}

	public function addContainer($name): AdminContainer
	{
		$control = new AdminContainer();
		$control->currentGroup = $this->currentGroup;

		$this->currentGroup?->add($control);

		return $this[$name] = $control;
	}

	/**
	 * @param string|null $pageType
	 * @param array<mixed> $params
	 * @param \Forms\LocaleContainer|null $copyControls
	 * @param bool $isOffline
	 * @param bool $required
	 * @param bool $content
	 * @param string $title
	 * @param bool $opengraph
	 * @param bool $linkToDetail
	 * @param bool $richSnippet
	 * @param array<\Base\DB\Shop>|null $shops
	 * @param \Base\DB\Shop|null $contextShop Shop, ke kterému stránka patří, když se nerozpadá na per-shop kontejnery
	 * @return array<string, \Forms\Container>
	 */
	public function addPageContainer(
		?string $pageType = null,
		array $params = [],
		?LocaleContainer $copyControls = null,
		bool $isOffline = false,
		bool $required = true,
		bool $content = false,
		string $title = 'URL a SEO',
		bool $opengraph = false,
		bool $linkToDetail = false,
		bool $richSnippet = false,
		array|null $shops = null,
		Shop|null $contextShop = null,
	): array {
		if (!$this->prettyPages) {
			return ['' => $this->addContainer('page')];
		}

		$shops ??= $this->shopsConfig->getAvailableShops();

		$containers = [];

		$baseContainer = $this->addContainer('page');

		foreach ($shops as $shop) {
			$shopIcon = $shop->icon ? "<img
                        width=\"24\"
                        height=\"24\"
                        src=\"data:image/png;base64,$shop->icon\"
                        alt=\"\"
                        title=\"Specifické nastavení pro obchod: $shop->name\"
                    />" : $shop->name . ': ';

			$containers[$shop->getPK()] = $this->addSubPageContainer(
				$baseContainer,
				$pageType,
				$params,
				$copyControls,
				$isOffline,
				false,
				$content,
				$title,
				$opengraph,
				$linkToDetail,
				$richSnippet,
				$shop,
				$shopIcon
			);
		}

		if (!$shops) {
			$containers[''] = $this->addSubPageContainer(
				$baseContainer,
				$pageType,
				$params,
				$copyControls,
				$isOffline,
				$required,
				$content,
				$title,
				$opengraph,
				$linkToDetail,
				$richSnippet,
				contextShop: $contextShop,
			);
		}

		return $containers;
	}

	/**
	 * @param array<mixed> $values
	 */
	public function uploadOpenGraphImage(AdminForm $adminForm, array &$values, Shop|null $shop = null): void
	{
		if (!isset($adminForm['page'])) {
			return;
		}

		$shopIndex = 'page_' . $shop?->getPK();

		if (!isset($adminForm['page'][$shopIndex]['opengraph']) || !$adminForm['page'][$shopIndex]['opengraph'] instanceof UploadImage) {
			return;
		}

		$image = $adminForm['page'][$shopIndex]['opengraph'];

		if ($image->isOk() && $image->isFilled()) {
			$values['opengraph'] = $image->upload($values['uuid'] . '.%2$s');
		} else {
			unset($values['opengraph']);
		}
	}

	public function addIntegerNullable(string $name, $label = null): TextInput
	{
		$element = (new TextInput($label))
			->setNullable();
		$element->addCondition(Form::FILLED)
			->addRule(Form::INTEGER);
		$element->setHtmlType('number');

		return $this[$name] = $element;
	}

	public function bind(
		?Structure $mainStructure,
		array $containerStructures = [],
		bool $setDefaultValues = true
	): void {
		foreach ($this->getComponentTree() as $control) {
			if (!$control instanceof BaseControl) {
				continue;
			}

			$structure = $mainStructure;
			$name = $control->getName();

			if ($control->getParent() instanceof LocaleContainer) {
				$name = $control->getParent()->getName();
			} elseif ($control->getParent() instanceof Container) {
				if (!isset($containerStructures[$control->getParent()->getName()])) {
					continue;
				}

				$structure = $containerStructures[$control->getParent()->getName()];
			}

			if (!$structure || !$structure->getColumn($name)) {
				continue;
			}

			if ($control instanceof TextBase) {
				$control->setNullable($structure->getColumn($name)->isNullable());
			}

			if (!$setDefaultValues) {
				continue;
			}

			$defaultValue = (new \ReflectionClass($structure->getColumn($name)->getEntityClass()))->getDefaultProperties()[$structure->getColumn($name)->getPropertyName()] ?? null;
			$control->setDefaultValue($structure->getColumn($name)->getDefault() ?? $defaultValue);
		}
	}
	
	/**
	 * @param array<mixed>|object $data
	 * @param bool $erase
	 * @return static
	 */
	public function setDefaults($data, bool $erase = false): static
	{
		if (isset($this['_defaults']) && $this['_defaults'] instanceof BaseControl) {
			$this['_defaults']->setDefaultValue(\json_encode($data));
		}

		return parent::setDefaults($data, $erase);
	}
	
	/**
	 * @return array<string>
	 */
	public function getTranslatedMutations(): array
	{
		$mut = [];

		foreach ($this->mutations as $m) {
			$mut[$m] = $this->translator->translate('admin.' . $m, $m);
		}

		return $mut;
	}

	/**
	 * @return array<mixed>
	 */
	public function getValuesWithAjax(): array
	{
		$values = $this->getValues('array');
		$data = $this->getHttpData();

		/**
		 * @var string $key
		 * @var array<mixed>|string $inputName
		 */
		foreach ($this->ajaxInputs[$this->getName()] ?? [] as $key => $inputName) {
			if (\is_array($inputName)) {
				$this->getValuesWithAjaxItem($values, $data[$key], $inputName);
			} elseif (isset($data[$inputName])) {
				$values[$inputName] = $data[$inputName];
			}
		}

		foreach ($this->getComponents() as $component) {
			if ($component instanceof AdminContainer) {
				$values[$component->getName()] = [];
				$this->getValuesWithAjaxContainer($values[$component->getName()], $data[$component->getName()] ?? [], $component);
			}
		}

		return $values;
	}

	/**
	 * Vyhodí z hodnot mutace, které mutation translator ve formuláři zakázal.
	 *
	 * Zakázaná mutace má pole `disabled`, takže je prohlížeč neodešle a `getValues()` je vrátí jako null —
	 * bez tohohle by se do entity zapsal null a existující obsah té mutace by se ztratil.
	 * @param array<mixed> $values
	 */
	public function stripInactiveMutations(array &$values): void
	{
		$translator = $this->getComponent(self::MUTATION_TRANSLATOR_NAME, false);

		if (!$translator instanceof LocaleContainer) {
			return;
		}

		$inactiveMutations = [];

		foreach ($this->getMutations() as $mutation) {
			$checkbox = $translator->getComponent($mutation, false);

			if (!$checkbox instanceof BaseControl || (bool) $checkbox->getValue()) {
				continue;
			}

			$inactiveMutations[] = $mutation;
		}

		if ($inactiveMutations === []) {
			return;
		}

		self::removeMutationsFromValues($this, $values, $inactiveMutations);
	}

	/**
	 * Validator for addRule() — nette/forms 3.2 types it as callable(Control, mixed): bool, so the parameters stay that wide.
	 * @param array{0: \Pages\DB\IPageRepository, 1: string|null, 2: string|null, 3: \Base\DB\Shop|null} $args
	 */
	public static function validateUrl(\Nette\Forms\Control $input, mixed $args): bool
	{
		if (!\is_array($args)) {
			throw new \InvalidArgumentException('validateUrl expects [repository, mutation, page uuid, shop] as the rule argument.');
		}
		
		/** @var \Pages\DB\IPageRepository $repository */
		[$repository, $mutation, $uuid, $selectedShop] = $args;

		$selectedShop ??= $input instanceof BaseControl ? self::resolveShopFromForm($input) : null;

		return (bool ) $repository->isUrlAvailable((string) $input->getValue(), $mutation, $uuid, $selectedShop);
	}

	private function addSubPageContainer(
		AdminContainer $baseContainer,
		?string $pageType = null,
		array $params = [],
		?LocaleContainer $copyControls = null,
		bool $isOffline = false,
		bool $required = true,
		bool $content = false,
		string $title = 'URL a SEO',
		bool $opengraph = false,
		bool $linkToDetail = false,
		bool $richSnippet = false,
		Shop|null $shop = null,
		string|null $shopIcon = null,
		Shop|null $contextShop = null,
	): Container {
		// Bez per-shop kontejnerů ($shop === null) se stránka i tak musí dohledat a validovat v rámci svého obchodu,
		// jinak lookup i kontrola unikátnosti URL prolezou napříč všemi obchody.
		$lookupShop = $shop ?? $contextShop;

		/** @var \Pages\DB\Page|null $page */
		$page = $pageType ? $this->pageRepository->getPageByTypeAndParams($pageType, null, $params, selectedShop: $lookupShop, filterOnlySelectedShop: true) : null;

		$pageContainer = $baseContainer->addContainer('page_' . $shop?->getPK());

		$group = $this->addGroup($title . ($shop ? ': ' . $shop->name : ''));
		$pageContainer->setCurrentGroup($group);

		$pageContainer->addHidden('uuid')->setNullable();
		$pageContainer->addLocaleText('url', Html::fromHtml($shopIcon . 'URL'))->forAll(function (TextInput $text, $mutation) use ($page, $pageType, $lookupShop, $shop): void {
			$text->addRule(
				[$this, 'validateUrl'],
				$this->translator->translate('admin.urlError', 'URL již existuje'),
				[$this->pageRepository, $mutation, $page?->getPK(), $lookupShop],
			)->setNullable($pageType !== 'index');

			if ($pageType === 'index') {
				$text->setRequired(false);
				$text->setHtmlAttribute('readonly', 'readonly');
			}

			if ($this->administrator->getIdentity() instanceof \Admin\DB\Administrator && !$this->administrator->getIdentity()->urlEditor && $page) {
				$text->setHtmlAttribute('readonly', 'readonly');
			}

			$text->setHtmlAttribute('data-copy-url-targets', "page[page_{$shop?->getPK()}][url]");
			$text->setHtmlAttribute('data-copy-url-source', 'name');
			$text->setHtmlAttribute('class', 'd-inline seo_url w-25');
			$text->setHtmlAttribute('style', 'width:50%!important; min-width:400px!important;');
		})->forAll(function (TextInput $text, $mutation) use ($linkToDetail, $page, $pageType, $required): void {
			if (isset($this[self::MUTATION_TRANSLATOR_NAME]) && $pageType !== 'index' && $required) {
				$text->addConditionOn($this[self::MUTATION_TRANSLATOR_NAME][$mutation], $this::EQUAL, true);
			}

			if (!isset($this[self::MUTATION_TRANSLATOR_NAME]) && $pageType !== 'index' && $required && $mutation === $this->getPrimaryMutation()) {
				$text->setRequired(true);
			}

			$this->monitor(Presenter::class, function (Presenter $presenter) use ($linkToDetail, $page, $text, $mutation): void {
				if ($linkToDetail && $page instanceof Entity && $page->getValue('url', $mutation)) {
					$baseUrl = $presenter->getHttpRequest()->getUrl();

					if ($page instanceof ShopEntity && ($shopsBaseUrls = $page->shop?->getBaseUrls())) {
						$baseUrl = $baseUrl->withHost(Arrays::first($shopsBaseUrls));
					}

					$mutatedUrl = $page->getValue('url', $mutation);
					$url = $baseUrl->getBaseUrl() . ($mutation === $this->getPrimaryMutation() ? $mutatedUrl : "$mutation/" . $mutatedUrl);

					$text->setHtmlAttribute("data-url-link-$mutation", "
						<a data-mutation='$mutation' class='ml-2' href='" . $url . "' target='_blank'>
						<i class='fas fa-external-link-alt'></i> " . $this->translator->translate('admin.showPage', 'Zobrazit stránku') . '
						</a>
					');
				}
			});
		});

		if ($isOffline) {
			$pageContainer->addCheckbox('isOffline', Html::fromHtml($shopIcon . $this->translator->translate('admin.isOffline', 'Nedostupná')))
				->setHtmlAttribute('data-info', $this->translator->translate('admin.isOfflineDescription', 'Na daném URL bude stránka jako stránka 404'));
		}

		$pageContainer->addLocaleText('title', Html::fromHtml($shopIcon . $this->translator->translate('admin.title', 'Titulek')))
			->forAll(function (TextInput $text): void {
				$text->setHtmlAttribute('data-characters', 70)
					->setHtmlAttribute('style', 'width: 450px !important');
			});

		$pageContainer->addLocaleTextArea('description', Html::fromHtml($shopIcon . $this->translator->translate('admin.description', 'Popisek')))
			->forAll(function (TextArea $text): void {
				$text->setHtmlAttribute('style', 'width: 862px !important;')
					->setHtmlAttribute('data-characters', 150);
			});

		if ($opengraph) {
			FileSystem::createDir($this->getUserDir() . '/' . Page::IMAGE_DIR . '/opengraph');

			$opengraphImage = $pageContainer->addImagePicker('opengraph', Html::fromHtml($shopIcon . $this->translator->translate('admin.image', 'OG: Obrázek')), [
				Page::IMAGE_DIR . '/opengraph' => static function (Image $image): void {
					$image->resize(1200, 628, Image::Cover);
				}]);

			$opengraphImage->setOption('description', Html::fromHtml($shopIcon . $this->translator->translate('admin.imageSizeInfo', 'Obrázek vkládejte o minimální velikosti %dx%d px', [1200, 628])));

			$opengraphImage->onDelete[] = function () use ($page): void {
				if ($page) {
					$page->update(['opengraph' => null]);
					$this->getPresenter()->redirect('this');
				}
			};
		}

		if ($content) {
			$pageContainer->addLocaleTextArea('content', Html::fromHtml($shopIcon . $this->translator->translate('admin.content', 'Obsah')))
				->forAll(function (TextArea $text): void {
					$text->setHtmlAttribute('style', 'width: 862px !important;');
				});
		}

		if ($richSnippet) {
			$pageContainer->addLocaleTextArea('richSnippet', Html::fromHtml($shopIcon . $this->translator->translate('admin.richSnippet', 'Rich snippet')))
				->forAll(function (TextArea $text): void {
					$text->setHtmlAttribute('style', 'width: 862px !important; min-height: 300px !important;');

					$text->setHtmlAttribute('data-info', "<a href='https://search.google.com/test/rich-results' target='_blank'><i class='fas fa-external-link-alt'></i> &nbsp;" .
						$this->translator->translate('admin.richSnippetValidator', 'Validátor') . '</a>');
				});
		}

		$pageContainer->addHidden('type', $pageType);
		$pageContainer->addHidden('params', $params ? \http_build_query($params) . '&' : '');
		$pageContainer->addHidden('shop', $page?->getValue('shop') ?: $lookupShop?->getPK())->setNullable();

		if ($page) {
			$pageContainer->setDefaults($page->toArray());
		}

		$copyControls?->forAll(function (TextInput $text): void {
			$shops = $this->shopsConfig->getAvailableShops();

			if (!$shops) {
				$shops[] = null;
			}

			$attribute = '';

			foreach ($shops as $shop) {
				foreach (['title', 'url'] as $field) {
					$attribute .= "page[page_{$shop?->getPK()}][$field],";
				}
			}

			$attribute = \rtrim($attribute, ',');

			$text->setHtmlAttribute('data-copy', $attribute);
		});

		return $pageContainer;
	}

	/**
	 * Shop kontejneru není znám (formulář nemá per-shop kontejnery) — vezmi obchod vybraný ve formuláři,
	 * ať se URL kontroluje jen v rámci obchodu, do kterého stránka poputuje.
	 */
	private static function resolveShopFromForm(BaseControl $input): Shop|null
	{
		$form = $input->getForm(false);

		if (!$form instanceof self) {
			return null;
		}

		$shopControl = $form->getComponent('shop', false);

		if (!$shopControl instanceof BaseControl) {
			return null;
		}

		$shopPk = $shopControl->getValue();

		if (!\is_string($shopPk) || $shopPk === '') {
			return null;
		}

		return $form->shopsConfig->getAvailableShops()[$shopPk] ?? null;
	}

	/**
	 * @param array<mixed> $values
	 * @param array<string> $mutations
	 */
	private static function removeMutationsFromValues(\Nette\Forms\Container $container, array &$values, array $mutations): void
	{
		foreach ($container->getComponents() as $name => $component) {
			if (!isset($values[$name]) || !\is_array($values[$name])) {
				continue;
			}

			if ($component instanceof LocaleContainer) {
				if ($component->getName() === self::MUTATION_TRANSLATOR_NAME) {
					continue;
				}

				foreach ($mutations as $mutation) {
					unset($values[$name][$mutation]);
				}

				continue;
			}

			if (!$component instanceof \Nette\Forms\Container) {
				continue;
			}

			self::removeMutationsFromValues($component, $values[$name], $mutations);
		}
	}
}
