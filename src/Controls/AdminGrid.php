<?php

declare(strict_types=1);

namespace Admin\Controls;

use Admin\DB\ChangelogRepository;
use Common\NumbersHelper;
use Forms\Container;
use Forms\Form;
use Grid\Column;
use Grid\Datalist;
use Nette\Application\ApplicationException;
use Nette\Application\Attributes\Persistent;
use Nette\Forms\Controls\BaseControl;
use Nette\Forms\Controls\Checkbox;
use Nette\Forms\Controls\MultiSelectBox;
use Nette\Forms\Controls\SelectBox;
use Nette\Forms\Controls\SubmitButton;
use Nette\Forms\Controls\TextInput;
use Nette\Http\Session;
use Nette\Localization\Translator;
use Nette\Utils\Arrays;
use Nette\Utils\Html;
use Nette\Utils\Strings;
use StORM\Collection;
use StORM\Entity;
use StORM\ICollection;
use StORM\Meta\RelationNxN;
use StORM\RelationCollection;

/**
 * @method onDelete(\StORM\Entity $object)
 */
class AdminGrid extends \Grid\Datagrid
{
	/**
	 * @var array<callable>
	 */
	public array $onDelete = [];

	/**
	 * @var array<callable(array $items): void>
	 */
	public array $onAfterGetItemsOnPage = [];

	public Translator $translator;

	public ?string $entityName = null;

	#[Persistent]
	public bool $showPaginator = false;
	
	private ?string $bulkFormId = null;
	
	/**
	 * @var array<string>|array<mixed>|null
	 */
	private ?array $bulkFormInputs = null;

	private ?string $bulkFormDefaultLink = null;

	/**
	 * @var callable|null
	 */
	private $bulkFormOnBeforeProcess = null;
	
	/**
	 * @var array<string>
	 */
	private array $bulkFormCopyRawValues = [];

	/** @var array<string, string> group name => label */
	private array $filterGroups = [];

	/** @var array<string, string> filter name => group name */
	private array $filterGroupMap = [];

	private string|null $currentFilterGroup = null;

	/**
	 * @var callable|null
	 */
	private $bulkFormOnProcess = null;

	/**
	 * @var callable|null
	 */
	private $bulkFormOnFormInit = null;

	private AdminFormFactory $formFactory;
	
	/**
	 * @var array<int>
	 */
	private array $itemsPerPage;

	private bool $showItemsPerPage;

	private string $appendClass = '';

	public function __construct(
		ICollection $source,
		?int $defaultOnPage = null,
		?string $defaultOrderExpression = null,
		?string $defaultOrderDir = null,
		bool $encodeId = false,
		?Session $session = null,
		bool $defaultShowPaginator = true
	) {
		parent::__construct($source, $defaultOnPage, $defaultOrderExpression, $defaultOrderDir, $encodeId);

		$this->onRender[] = function (\Nette\Utils\Html $tbody, array $columns): void {
			if (\count($tbody) === 0) {
				$tNoResult = $this->translator->translate('admin.gridNoResult', 'Žádný výsledek. Zkuste změnit nebo vymazat filtry.');
				$td = \Nette\Utils\Html::el('td', ['colspan' => \count($columns)])->setHtml('<i>' . $tNoResult . '</i>')->class('text-center p-2');
				$tbody->addHtml((\Nette\Utils\Html::el('tr')->addHtml($td)));
			}
		};

		$this->onLoadState[] = function (Datalist $datalist, $params) use ($session): void {
			if (($params['sessionIgnoreLoad'] ?? 0) || ($params['sessionIgnore'] ?? 0)) {
				return;
			}

			Datalist::loadSession($datalist, $params, $session->getSection('admingrid-' . $datalist->getPresenter()->getName() . $datalist->getName()));
		};

		$this->onSaveState[] = function (Datalist $datalist, $params) use ($session): void {
			if (($datalist->getParameters()['sessionIgnoreSave'] ?? 0) || ($datalist->getParameters()['sessionIgnore'] ?? 0)) {
				return;
			}

			Datalist::saveSession($datalist, $params, $session->getSection('admingrid-' . $datalist->getPresenter()->getName() . $datalist->getName()));
		};

		$this->onAnchor[] = function (AdminGrid $grid) use ($defaultOnPage, $defaultShowPaginator): void {
			$grid->template->setFile(__DIR__ . '/adminGrid.latte');
//			$grid->template->paginator = $grid->getPaginator(true);
			$grid->template->onpage = $grid->getName() . '-onpage';
			$grid->template->page = $grid->getName() . '-page';
			$grid->template->showItemsPerPage = $this->showItemsPerPage;
			$grid->template->itemsPerPage = $this->itemsPerPage;
			$grid->template->showPaginator = $defaultShowPaginator || $this->showPaginator;
			$grid->template->appendClass = $this->appendClass;
			$grid->template->itemCountMessage = $this->translator->translate('admin.itemCountMessage', 'Položek');
			$grid->template->defaultShowPaginator = $defaultShowPaginator;
			$grid->template->filterGroups = $this->filterGroups;
			$grid->template->filterGroupMap = $this->filterGroupMap;

			if (!$this->showItemsPerPage) {
				if ($defaultOnPage) {
					$grid->setOnPage($defaultOnPage);
				}

				$grid->setOnPage($grid->getDefaultOnPage());
			}

			[$orderColumn, $orderDirection] = \explode('-', $this->getOrderParameter());

			foreach ($this->columns as $column) {
				$column->onRender[] = function (\Nette\Utils\Html $th) use ($orderColumn, $orderDirection, $column): void {
					if ($column->getOrderExpression() && $orderColumn === $column->getOrderExpression()) {
						$sortClass = \str_contains($orderColumn, 'DESC') ? 'fa fa-sort-amount-down' : ($orderDirection === 'ASC' ? 'fa fa-sort-amount-up-alt' : 'fa fa-sort-amount-down');
						$th->setHtml('<i class="mr-1 ' . $sortClass . '"></i>' . $th->getHtml());
					}
				};

				$column->onRenderCell[] = function (Html $td, $object): void {
					if (\str_contains($td[0], 'btn-sm')) {
						$td->class('fit');
					}
				};
			}
		};
	}
	
	/**
	 * @deprecated not working
	 */
	public function setChangelogRepository(ChangelogRepository $changelogRepository): void
	{
		unset($changelogRepository);
		// removed for rework
	}

	public function setItemsPerPage(array $items): void
	{
		$this->itemsPerPage = $items;
	}

	public function setShowItemsPerPage(bool $show): void
	{
		$this->showItemsPerPage = $show;
	}

	public function showPaginator(bool $show): void
	{
		$this->showPaginator = $show;
	}

	public function addGridClass(string $classes): void
	{
		$this->appendClass = $classes;
	}

	public function setTranslator(Translator $translator): void
	{
		$this->translator = $translator;
	}

	public function setLogging(string $entityName): void
	{
		$this->entityName = $entityName;
	}

	public function setFormsFactory(AdminFormFactory $formFactory): void
	{
		$this->formFactory = $formFactory;
	}

	/**
	 * @deprecated
	 */
	public function addColumnSelectorMinimal(array $wrapperAttributes = []): Column
	{
		return $this->addColumnSelector($wrapperAttributes);
	}

	public function addColumnSelector(array $wrapperAttributes = []): Column
	{
		return parent::addColumnSelector($wrapperAttributes + ['class' => 'fit']);
	}

	public function addColumnTextFit($th, $expressions, $td, ?string $orderExpression = null, array $wrapperAttributes = []): Column
	{
		$column = parent::addColumnText($th, $expressions, $td, $orderExpression, $wrapperAttributes + ['class' => 'fit']);
		$column->onRenderCell[] = [$this, 'decoratorNowrap'];

		return $column;
	}

	public function addColumnImage(string $expression, string $dir, string $subDir = 'thumb', string $th = ''): Column
	{
		return $this->addColumn($th, function ($entity) use ($dir, $expression, $subDir) {
			$baseUrl = $this->getPresenter()->getHttpRequest()->getUrl()->getBaseUrl();

			foreach (\explode('.', $expression) as $property) {
				if (!$entity) {
					return null;
				}

				$entity = $entity->$property;
			}

			if ($entity === null) {
				$path = $baseUrl . '/public/admin/img/no-image-icon.png?t=' . \time();

				return "<img src='$path' style='height:32px;'>";
			}

			$subDir = $subDir ? $subDir . '/' : '';

			$path = $baseUrl . '/userfiles/' . $dir . '/' . $subDir . $entity . '?t=' . \time();

			return "<img src='$path' style='height:32px;'>";
		}, '%s', null, ['class' => 'fit']);
	}

	public function addColumnInputText($th, string $name, $setValueExpression = '', $defaultValue = '', ?string $orderExpression = null, array $wrapperAttributes = [], bool $required = false): Column
	{
		return $this->addColumnInput($th, $name, function () use ($required) {
			$textbox = new TextInput();
			$textbox->setHtmlAttribute('class', 'form-control form-control-sm');

			if ($required) {
				$textbox->setRequired();
			}

			return $textbox;
		}, $setValueExpression, $defaultValue, $orderExpression, ['class' => 'minimal'] + $wrapperAttributes);
	}

	public function addColumnInputInteger(
		$th,
		string $name,
		$setValueExpression = '',
		$defaultValue = '',
		?string $orderExpression = null,
		array $wrapperAttributes = [],
		bool $required = false
	): Column {
		return $this->addColumnInput($th, $name, function () use ($required) {
			$textbox = new TextInput();
			$textbox->setHtmlAttribute('class', 'form-control form-control-sm');
			$textbox->addRule(Form::INTEGER);

			if ($required) {
				$textbox->setRequired();
			}

			return $textbox;
		}, $setValueExpression, $defaultValue, $orderExpression, ['class' => 'minimal'] + $wrapperAttributes);
	}

	public function addColumnInputFloat(
		$th,
		string $name,
		$setValueExpression = '',
		$defaultValue = '',
		?string $orderExpression = null,
		array $wrapperAttributes = ['class' => 'minimal'],
		bool $required = false
	): void {
		$this->addColumnInput($th, $name, function () use ($required) {
			$textbox = new TextInput();
			$textbox->setHtmlAttribute('class', 'form-control form-control-sm');
			$textbox->setNullable(true);
			$textbox->addCondition(Form::FILLED)->addRule(Form::FLOAT);

			if ($required) {
				$textbox->setRequired();
			}

			return $textbox;
		}, $setValueExpression, $defaultValue, $orderExpression, $wrapperAttributes);
	}

	public function addColumnInputPrice($th, string $name, string $rateProperty = 'rate'): Column
	{
		$grid = $this;

		return $this->addColumnInput($th, $name, function ($id) use ($grid, $name, $rateProperty) {
			$textbox = new TextInput();
			$textbox->setHtmlAttribute('class', 'form-control form-control-sm');

			if ($id) {
				$vat = \str_contains($name, 'Vat') !== false;
				$textbox->setHtmlAttribute('data-vat', !$vat ? '0' : '1');
				$rate = (float) \str_replace(',', '.', (string) $grid->getItemsOnPage()[$id]->$rateProperty);

				$textbox->setHtmlAttribute('data-vatMultiplier', !$vat ? 100 / (100 + $rate) : (100 + $rate) / 100);
			}

			$textbox->setNullable(true);
			$textbox->addCondition(Form::FILLED)->addRule(Form::FLOAT);

			return $textbox;
		}, '', '', null, []);
	}

	public function addColumnInputCheckbox($th, string $name, $setValueExpression = '', $defaultValue = '', ?string $orderExpression = null, array $wrapperAttributes = []): Column
	{
		return $this->addColumnInput($th, $name, function () {
			$checkbox = new Checkbox();
			$checkbox->setHtmlAttribute('class', 'form-check form-control-sm');

			return $checkbox;
		}, $setValueExpression, $defaultValue, $orderExpression, ['class' => 'minimal'] + $wrapperAttributes);
	}

	public function addColumnInputSelect($th, string $name, $setValueExpression = '', $defaultValue = '', ?string $orderExpression = null, array $wrapperAttributes = [], $items = null): void
	{
		$this->addColumnInput($th, $name, function () use ($items) {
			$selectBox = new SelectBox(null, $items);
			$selectBox->setHtmlAttribute('class', 'form-control form-control-sm');

			return $selectBox;
		}, $setValueExpression, $defaultValue, $orderExpression, $wrapperAttributes);
	}

	public function addColumnPriority(): Column
	{
		return $this->addColumnInputInteger($this->translator->translate('admin.priority', 'Pořadí'), 'priority', '', '', 'priority', [], true);
	}

	public function addColumnHidden(): Column
	{
		return $this->addColumnInputCheckbox('<i title="' . $this->translator->translate('admin.hidden', 'Skryto') . '" class="far fa-eye-slash"></i>', 'hidden', '', '', 'hidden');
	}

	public function addColumnLinkDetail(string $destination = 'detail', array $arguments = []): Column
	{
		return $this->addColumn('', function ($object, $datagrid) use ($destination, $arguments) {
			return $datagrid->getPresenter()->link($destination, [$object instanceof Entity ? $object : \call_user_func($this->idCallback, $object)] + $arguments);
		}, '<a class="btn btn-primary btn-sm text-xs" href="%s" title="' . $this->translator->translate('admin.edit', 'Upravit') . '"><i class="far fa-edit"></i></a>', null, ['class' => 'minimal']);
	}

	public function addColumnLink(string $destination, string $label = '', ?string $th = null, $wrappers = ['class' => 'minimal']): Column
	{
		return $this->addColumn($th, function ($object, $datagrid) use ($destination) {
			return $datagrid->getPresenter()->link($destination, $object instanceof Entity ? $object : \call_user_func($this->idCallback, $object));
		}, '<a class="btn btn-outline-primary btn-sm text-xs" style="white-space: nowrap" href="%s">' . $label . '</a>', null, $wrappers);
	}

	public function addColumnMutations(string $property, bool $nullable = true): void
	{
		$this->addColumn($this->translator->translate('admin.mutations', 'Mutace'), function (Entity $object) use ($property, $nullable) {
			$img = [];
			$baseUrl = $this->getPresenter()->getHttpRequest()->getUrl()->getBaseUrl();

			foreach ($this->formFactory->formFactory->getDefaultMutations() as $mutation) {
				[$flagsPath, $flagsExt, $flagsMap] = $this->formFactory->formFactory->getDefaultFlagsConfiguration();

				if ($nullable) {
					$style = $object->getValue($property, $mutation) === null ? 'filter: grayscale(100%);' : '';
				} else {
					$style = !$object->getValue($property, $mutation) ? 'filter: grayscale(100%);' : '';
				}

				$img[] = "<img class='mutation-flag' style='$style' src='$baseUrl$flagsPath/$flagsMap[$mutation].$flagsExt' alt='$mutation' title='$mutation'>";
			}

			return \implode('&nbsp;', $img);
		}, '%s', null, ['class' => 'fit']);
	}

	/**
	 * @param callable|null $beforeDeleteCallback Callback that will be called before object removal. If callback throw exception, it will catch it and object will not be deleted.
	 * @param bool $override If true, object will not be automatically delete. You can delete it manually in callback.
	 * @param callable|null $condition Condition callback, must return boolean
	 * @param callable|null $afterDeleteCallback Called once at the end, no parameter is passed, if condition is false then this is not called!
	 */
	public function addColumnActionDelete(?callable $beforeDeleteCallback = null, bool $override = false, ?callable $condition = null, ?callable $afterDeleteCallback = null): Column
	{
		$confirmJS = 'return confirm("' . $this->translator->translate('admin.really', 'Opravdu?') . '")';
		$removeLabel = $this->translator->translate('admin.remove', 'Smazat');
		
		return $this->addColumnAction(
			'',
			"<a href=\"%s\" class='btn btn-danger btn-sm text-xs' title='" . $removeLabel . "' onclick='" . $confirmJS . "'><i class='far fa-trash-alt'></i></a>",
			function ($object) use ($beforeDeleteCallback, $override, $condition, $afterDeleteCallback): void {
				try {
					$this->getPresenter()->flashMessage($this->translator->translate('admin.done', 'Provedeno'), 'success');

					if ($condition) {
						$allowed = $condition($object);
					}

					if (!$condition || (isset($allowed) && $allowed === true)) {
						if ($beforeDeleteCallback) {
							$beforeDeleteCallback($object);
						}

						if (isset($this->onDelete)) {
							$this->onDelete($object);
						}

						$this->onDeleteRow($object);

						if (!$override) {
							$this->getSource()
								->setGroupBy([])
								->setOrderBy([])
								->where($this->getSource(false)->getPrefix() . $this->getSourceIdName(), \call_user_func($this->idCallback, $object))
								->delete();
						}
					} else {
						$this->getPresenter()->flashMessage($this->translator->translate('admin.unableToRemoveItem', 'Chyba: Je zákázáno tuto položku smazat!'), 'error');
						$this->getPresenter()->redirect('this');
					}
				} catch (\Exception $e) {
					$this->getPresenter()->flashMessage($this->translator->translate('admin.unableToRemove', 'Chyba: Nelze smazat.'), 'error');
				}

				if ($afterDeleteCallback) {
					$afterDeleteCallback();
				}

				$this->getPresenter()->redirect('this');
			},
			[],
			null,
			['class' => 'minimal'],
		);
	}

	public function addColumnActionDeleteSystemic(?callable $beforeDeleteCallback = null, bool $override = false, ?callable $afterDeleteCallback = null): Column
	{
		$column = $this->addColumnActionDelete($beforeDeleteCallback, $override, function (Entity $object) {
			return \method_exists($object, 'isSystemic') && !$object->isSystemic();
		}, $afterDeleteCallback);

		$column->onRenderCell[] = function (\Nette\Utils\Html $td, Entity $object): void {
			if (\method_exists($object, 'isSystemic') && $object->isSystemic()) {
				$td[0] = "<button type='button' class='btn btn-sm btn-danger disabled' title='Systémová stránka'><i class='far fa-trash-alt'></i></button>";
			}
		};

		return $column;
	}

	/**
	 * @param array $processNullColumns Simple array with names of columns to be nulled if empty.
	 * @param array $processTypes Asociative array where key is name of column and value desired type.
	 * @param string|null $sourceIdName Name of source primary key
	 * @param bool $ignore add ignore to update expression
	 * @param callable|null $onProcessType Callback called for every column in $processTypes to do custom processing
	 * @param callable|null $onRowUpdate Called on every row update with new data
	 * @param bool $diff Check diff on every row
	 * @param callable|null $overrideCallback If set, all other options is ingored and this callback must process data
	 * @param callable|null $oneTimeBeforeCallback Callback called once before any processing on submit click. No data passed. Good for e.g. cache clearing.
	 * @param callable|null $oneTimeAfterCallback Callback called once after all processing on submit click. No data passed. Good for e.g. cache clearing.
	 */
	public function addButtonSaveAll(
		array $processNullColumns = [],
		array $processTypes = [],
		?string $sourceIdName = null,
		bool $ignore = false,
		?callable $onProcessType = null,
		?callable $onRowUpdate = null,
		bool $diff = true,
		?callable $overrideCallback = null,
		?callable $oneTimeBeforeCallback = null,
		?callable $oneTimeAfterCallback = null,
	): void {
		$grid = $this;
		$defaults = $this->getForm()->addHidden('_defaults')->setNullable(true)->setOmitted(true);

		$submit = $this->getForm()->addSubmit('submit', $this->translator->translate('admin.save', 'Uložit'));
		$submit->setHtmlAttribute('class', 'btn btn-sm btn-primary');

		$grid->onRender[] = function () use ($defaults, $grid): void {
			$defaults->setDefaultValue(\json_encode($grid->inputsValues));
		};

		$submit->onClick[] = function ($button) use (
			$grid,
			$defaults,
			$processNullColumns,
			$processTypes,
			$sourceIdName,
			$ignore,
			$onProcessType,
			$onRowUpdate,
			$diff,
			$overrideCallback,
			$oneTimeBeforeCallback,
			$oneTimeAfterCallback
		): void {
			if ($oneTimeBeforeCallback) {
				$oneTimeBeforeCallback();
			}

			if ($overrideCallback) {
				$overrideCallback();
			} else {
				$array = \json_decode($defaults->getValue(), true);

				foreach ($grid->getInputData() as $id => $data) {
					$object = $grid->getSource()->where($sourceIdName ?? $grid->getSource(false)->getPrefix() . $grid->getSourceIdName(), $id)->first();

					// filter data
					if ($diff && isset($array[$id])) {
						$data = \array_diff_assoc($data, $array[$id]);

						if (!$data) {
							continue;
						}
					}

					foreach ($processNullColumns as $column) {
						$data[$column] ??= null;
					}

					foreach ($processTypes as $key => $value) {
						if (\array_search($key, $processNullColumns) !== false && $data[$key] === null) {
							continue;
						}

						if ($onProcessType) {
							$onProcessType($key, $data, $value, $object);
						} else {
							$newValue = $data[$key] ?? null;

							if ($value === 'float') {
								$data[$key] = \floatval(\str_replace(',', '.', $newValue));

								continue;
							}

							$data[$key] = \settype($newValue, $value) ? $newValue : null;
						}
					}

					if ($onRowUpdate) {
						$onRowUpdate($id, $data, $object);
					}

					$this->onUpdateRow($id, $data);

					if (\count($data) === 0) {
						continue;
					}

					$grid->getSource()
						->setGroupBy([])
						->where($sourceIdName ?? $grid->getSource(false)->getPrefix() . $grid->getSourceIdName(), $id)
						->update($data, $ignore, $grid->getSource(false)->getPrefix(false));
				}
			}

			if ($oneTimeAfterCallback) {
				$oneTimeAfterCallback();
			}

			$grid->getPresenter()->flashMessage($this->translator->translate('admin.saved', 'Uloženo'), 'success');
			$grid->getPresenter()->redirect('this');
		};
	}

	/**
	 * @param callable|null $beforeDeleteCallback Callback that will be called before object removal. If callback throw exception, it will catch it and object will not be deleted.
	 * @param bool $override If true, object will not be automatically delete. You can delete it manually in callback.
	 * @param callable|null $condition Condition callback, must return boolean
	 * @param string|null $sourceIdName Name of source primary key
	 * @param callable|null $oneTimeBeforeCallback Callback called once before any processing on submit click. No data passed. Good for e.g. cache clearing.
	 * @param callable|null $oneTimeAfterCallback Callback called once after all processing on submit click. No data passed. Good for e.g. cache clearing.
	 */
	public function addButtonDeleteSelected(
		?callable $beforeDeleteCallback = null,
		bool $override = false,
		?callable $condition = null,
		?string $sourceIdName = null,
		?callable $oneTimeBeforeCallback = null,
		?callable $oneTimeAfterCallback = null,
	): void {
		$grid = $this;
		$submit = $this->getForm()->addSubmit('deleteAll', $this->translator->translate('admin.remove', 'Smazat'));
		$submit->setHtmlAttribute('class', 'btn btn-sm btn-danger');
		$submit->setHtmlAttribute('onClick', 'return confirm("' . $this->translator->translate('admin.really', 'Opravdu?') . '")');
		$submit->onClick[] = function ($button) use ($grid, $beforeDeleteCallback, $override, $condition, $sourceIdName, $oneTimeBeforeCallback, $oneTimeAfterCallback): void {
			if ($oneTimeBeforeCallback) {
				$oneTimeBeforeCallback();
			}

			$warning = false;

			foreach ($grid->getSelectedIds() as $id) {
				$object = $grid->getSource()->setGroupBy([])->where($sourceIdName ?? $grid->getSourceIdName(), $id)->first();

				if ($condition) {
					$allowed = $condition($object);

					if (!$allowed) {
						$warning = true;

						continue;
					}
				}

				if ($condition && (!isset($allowed) || $allowed !== true)) {
					continue;
				}

				if ($beforeDeleteCallback) {
					$beforeDeleteCallback($object);
				}

				if (isset($this->onDelete)) {
					$this->onDelete($object);
				}

				if ($override || !$object) {
					continue;
				}

				try {
					$object->delete();
				} catch (\Throwable $exception) {
					$warning = true;
				}
			}

			if ($warning) {
				$grid->getPresenter()->flashMessage($this->translator->translate('admin.cantBeRemoved', 'Varování: Některé položky nebylo možné smazat!'), 'warning');
			}

			if ($oneTimeAfterCallback) {
				$oneTimeAfterCallback();
			}

			$grid->getPresenter()->flashMessage($this->translator->translate('admin.done', 'Provedeno'), 'success');
			$grid->getPresenter()->redirect('this');
		};
	}

	public function decoratorEmpty(Html $td, $object): void
	{
		unset($object);
		
		if (Strings::trim(\strip_tags($td->getHtml()))) {
			return;
		}
		
		$td->setHtml('');
	}

	public function decoratorNowrap(Html $td, $object): void
	{
		unset($object);
		
		$td->addAttributes(['style' => 'white-space: nowrap;']);
	}

	public function decoratorNumber(Html $td, $object): void
	{
		unset($object);
		
		$td->addAttributes(['style' => 'white-space: nowrap; text-align: right;']);
	}

	public function setFilterGroup(string|null $name, string|null $label = null): void
	{
		if ($name === null) {
			$this->currentFilterGroup = null;

			return;
		}

		$this->currentFilterGroup = $name;

		if (isset($this->filterGroups[$name])) {
			return;
		}

		$this->filterGroups[$name] = $label ?? $name;
	}

	public function addFilterExpression($name, callable $callback, $defaultValue = null): void
	{
		parent::addFilterExpression($name, $callback, $defaultValue);

		if ($this->currentFilterGroup === null) {
			return;
		}

		$this->filterGroupMap[$name] = $this->currentFilterGroup;
	}

	/**
	 * @param array{0: string, 1?: array<int|string, mixed>}|array<string> $resetLink First item is link as string. Second argument to link.
	 */
	public function addFilterButtons(array $resetLink = ['default']): void
	{
		$grid = $this;
		/** @var \Nette\Application\UI\Form $filterForm */
		$filterForm = $grid->getFilterForm();
		
		$filterForm->addSubmit('submit', $this->translator->translate('admin.filter', 'Filtrovat'))->setHtmlAttribute('class', 'btn btn-sm btn-primary form-control-sm');
		
		$filterForm->onSuccess[] = function (\Nette\Forms\Form $form): void {
			$this->setPage(1);
		};

		$reset = $filterForm->addSubmit('reset', $this->translator->translate('admin.cancelFilter', 'Zrušit'))->setHtmlAttribute('class', 'btn btn-sm btn-secondary form-control-sm');
		$reset->onClick[] = function () use ($grid, $resetLink): void {
			// for persistance session storage
			$grid->setFilters(null);
			$grid->setPage(1);
			$grid->setOrder(null);

			if (isset($resetLink[1])) {
				$grid->getPresenter()->redirect($resetLink[0], $resetLink[1]);
			} else {
				$grid->getPresenter()->redirect($resetLink[0]);
			}
		};
	}

	public function addFilterTextInput(string $name, array $columns, ?string $label = null, ?string $placeholder = null, ?string $defaultValue = null, string $likeFormat = '%%%s%%'): void
	{
		$query = '';

		foreach ($columns as $column) {
			$query .= " $column LIKE :$name OR";
		}

		$query = Strings::substring($query, 0, -2);

		$input = $this->addFilterText(function (ICollection $source, $value) use ($name, $query, $likeFormat): void {
			if (Strings::length($value) === 0) {
				return;
			}

			$source->where($query, [$name => \vsprintf($likeFormat, [$value])]);
		}, $defaultValue, $name, $label);

		if ($placeholder) {
			$input->setHtmlAttribute('placeholder', $placeholder);
		}

		$input->setHtmlAttribute('class', 'form-control form-control-sm');
	}

	/**
	 * @deprecated Use addFilterSelect2Input instead.
	 */
	public function addFilterSelectInput(
		string $name,
		string $query,
		?string $label = null,
		?string $placeholder = null,
		?string $defaultValue = null,
		?array $items = null,
		string $variableName = 'q'
	): SelectBox {
		$input = $this->addFilterSelect(function (ICollection $source, $value) use ($query, $variableName): void {
			if ($value !== '') {
				$source->where($query, [$variableName => "$value"]);
			}
		}, $defaultValue, $name, $label, $items);

		if ($placeholder) {
			$input->setPrompt($placeholder);
		}

		$input->setHtmlAttribute('class', 'form-control form-control-sm');

		return $input;
	}

	public function addFilterSelect2Input(
		string $name,
		string $query,
		?string $label = null,
		?string $placeholder = null,
		?string $defaultValue = null,
		?array $items = null,
		string $variableName = 'q'
	): SelectBox {
		$input = $this->addFilterSelect2(function (ICollection $source, $value) use ($query, $variableName): void {
			if ($value !== '') {
				$source->where($query, [$variableName => "$value"]);
			}
		}, $defaultValue, $name, $label, $items);

		if ($placeholder) {
			$input->setPrompt($placeholder);
		}

		$input->setHtmlAttribute('class', 'form-control form-control-sm');

		return $input;
	}

	public function addFilterMultiSelect2Input(
		string $name,
		string $query,
		?string $label = null,
		?string $placeholder = null,
		?string $defaultValue = null,
		?array $items = null,
		string $variableName = 'q'
	): MultiSelectBox {
		$input = $this->addFilterMultiSelect2(function (ICollection $source, $value) use ($query, $variableName): void {
			if ($value !== '') {
				$source->where($query, [$variableName => "$value"]);
			}
		}, $defaultValue, $name, $label, $items);

		if ($placeholder) {
			$input->setHtmlAttribute('placeholder', $placeholder);
		}

		$input->setHtmlAttribute('class', 'form-control form-control-sm');

		return $input;
	}

	public function addFilterCheckboxInput(string $name, string $query, ?string $label = null): void
	{
		$input = $this->addFilterCheckbox(function (ICollection $source, $value) use ($query): void {
			$source->where($query);
		}, null, $name, $label);

		$input->setHtmlAttribute('class', 'mt-2 mr-1');
		$input->getLabelPrototype()->setAttribute('class', 'form-check-label');
	}

	public function addButtonBulkEdit(
		string $bulkFormId,
		array $inputs,
		string $gridId = 'grid',
		string $name = 'bulkEdit',
		string $label = 'Hromadná úprava',
		string $link = 'bulkEdit',
		string $defaultLink = 'default',
		?callable $onBeforeProcess = null,
		?callable $onProcess = null,
		array $copyRawValues = [],
		?callable $onFormInit = null
	): void {
		$this->setBulkForm($bulkFormId, $inputs, $defaultLink, $onBeforeProcess, $onProcess, $copyRawValues, $onFormInit);

		$submit = $this->getForm()->addSubmit($name, $label)->setHtmlAttribute('class', 'btn btn-outline-primary btn-sm');
		$submit->onClick[] = function ($button) use ($link, $gridId): void {
			$params = [$this->getName() . '-selected' => $this->getSelectedIds()];
			$params['grid'] = $gridId;

			foreach ($this->getFilters() as $name => $value) {
				$params[$this->getName() . '-' . $name] = $value;
			}

			$this->getPresenter()->redirect($link, $params);
		};
	}

	public function setBulkForm(
		string $bulkFormId,
		array $input,
		string $defaultLink,
		?callable $onBeforeProcess = null,
		?callable $onProcess = null,
		array $copyRawValues = [],
		?callable $onFormInit = null
	): void {
		$this->bulkFormId = $bulkFormId;
		$this->bulkFormInputs = $input;
		$this->bulkFormDefaultLink = $defaultLink;
		$this->bulkFormOnBeforeProcess = $onBeforeProcess;
		$this->bulkFormOnProcess = $onProcess;
		$this->bulkFormCopyRawValues = $copyRawValues;
		$this->bulkFormOnFormInit = $onFormInit;
	}

	public function createComponentBulkForm(): Form
	{
		if (!$this->bulkFormId) {
			throw new ApplicationException('Bulk form is not set, call ->setBulkForm($bulkFormId, $inputs) or addButtonBulkEdit');
		}

		/** @var \Nette\Application\UI\Form $sourceForm */
		$sourceForm = $this->getPresenter()->getComponent($this->bulkFormId);

		if (!$sourceForm instanceof AdminForm) {
			$sourceForm = $sourceForm->getComponent('form');
		}

		$ids = $this->getParameter('selected') ?: [];
		$totalNo = $this->getPaginator()->getItemCount();
		$selectedNo = \count($ids);

		$form = $this->formFactory->create();
		$form->setAction($this->link('this', ['selected' => $this->getParameter('selected')]));
		$form->addRadioList('bulkType', 'Upravit', [
			'selected' => "vybrané ($selectedNo)",
			'all' => "celý výsledek ($totalNo)",
		])->setDefaultValue('selected');

		$keep = $form->addContainer('keep');
		$values = $form->addContainer('values');
		$keepOptions = ['none' => 'Původní', 'replace' => 'Nahradit', 'add' => 'Přidat', 'remove' => 'Odebrat'];

		foreach ($this->bulkFormInputs as $key => $name) {
			$components = \is_array($name) ? $name : [$name];

			foreach ($components as $nameParsed) {
				$container = \is_string($key) ? $sourceForm[$key] : $sourceForm;

				try {
					$component = $container->getComponent($nameParsed);
				} catch (\Exception $e) {
					continue;
				}

				$container->removeComponent($component);

				if ($component instanceof BaseControl) {
					if ($component instanceof MultiSelectBox) {
						$keep->addSelect($nameParsed, null, $keepOptions)->setDefaultValue('none');
					} else {
						$keep->addCheckbox($nameParsed, ' Původní')->setDefaultValue(true);
					}

					$component->getRules()->reset();
					$component->setRequired(false);

					$values->addComponent($component, $nameParsed);
				} elseif ($component instanceof Container) {
					foreach ($component->getControls() as $input) {
						if (!$input instanceof BaseControl) {
							continue;
						}

						if ($input instanceof MultiSelectBox) {
							$keep->addSelect($nameParsed . '_' . $input->getName(), null, $keepOptions)->setDefaultValue('none');
						} else {
							$keep->addCheckbox($nameParsed . '_' . $input->getName(), 'Původní')->setDefaultValue(true);
						}

						$input->getRules()->reset();
						$input->setRequired(false);
						$input->setParent(null);

						$values->addComponent($input, $nameParsed . '_' . $input->getName());
					}
				}
			}
		}

		$form->addSubmit('submitAndBack', 'Uložit a zpět');

		if ($this->bulkFormOnFormInit) {
			$form = \call_user_func($this->bulkFormOnFormInit, $form);
		}

		$form->onSuccess[] = function (AdminForm $form) use ($ids): void {
			$values = $form->getValues('array');
			$rawValues = $form->getPresenter()->getHttpRequest()->getPost();

			foreach ($this->bulkFormCopyRawValues as $from => $to) {
				if (isset($rawValues['values'][$from])) {
					$values['values'][$to] = $rawValues['values'][$from];
				}
			}

			$source = $this->getSource(false);
			$ids = $values['bulkType'] === 'selected' ? $ids : $this->getFilteredSource()->toArrayOf($this->getSourceIdName());

			foreach ($values['keep'] as $name => $keep) {
				if ($keep === false) {
					continue;
				}

				if ($keep === 'none' || $keep === true) {
					unset($values['values'][$name]);

					continue;
				}

				$relationName = null;
				$nameWithoutSuffix = \str_contains($name, '_') ? Strings::before($name, '_') : null;

				if ($values['values'][$name] &&
					$nameWithoutSuffix &&
					$source instanceof Collection && $source->getRepository()->getStructure()->getRelation($nameWithoutSuffix) instanceof RelationNxN) {
					$relationName = $nameWithoutSuffix;
				} elseif ($values['values'][$name] && $source instanceof Collection && $source->getRepository()->getStructure()->getRelation($name) instanceof RelationNxN) {
					$relationName = $name;
				}

				if ($relationName && $source instanceof Collection) {
					foreach ($ids as $id) {
						$relation = new RelationCollection($source->getRepository(), $source->getRepository()->getStructure()->getRelation($relationName), $id);

						if ($keep === 'add') {
							$relation->relate($values['values'][$name]);
						}

						if ($keep === 'replace') {
							$relation->unrelateAll();
							$relation->relate($values['values'][$name]);
						}

						if ($keep === 'remove') {
							$relation->unrelate($values['values'][$name]);
						}

						continue;
					}

					unset($values['keep'][$name]);
					unset($values['values'][$name]);
				}

				continue;
			}

			$relations = [];

			foreach ($values['values'] as $key => $value) {
				if (isset($form['values'][$key]) && $form['values'][$key] instanceof MultiSelectBox) {
					$relations[$key] = $values['values'][$key];
					unset($values['values'][$key]);
				}
			}

			if (\count($values['values']) === 0 && \count($relations) === 0) {
				return;
			}
			
			if ($this->bulkFormOnBeforeProcess) {
				[$values, $relations] = \call_user_func($this->bulkFormOnBeforeProcess, $values, $relations);
			}

			foreach ($ids as $id) {
				/** @var \StORM\Entity|null $object */
				$object = $this->getSource()->where($this->getSource()->getPrefix() . $this->getSourceIdName(), $id)->setGroupBy([])->first();

				if (!$object) {
					continue;
				}

				$localValues = $values;
				$localRelations = $relations;

				if ($this->bulkFormOnProcess) {
					[$localValues, $localRelations] = \call_user_func($this->bulkFormOnProcess, $id, $object, $localValues, $localRelations);
				}

				$updateKeys = [];

				foreach ($localValues['values'] as $key => $value) {
					$prop = new \ReflectionProperty($object::class, $key);
					/** @phpstan-ignore-next-line */
					$type = $prop->getType()->getName();

					if ($type === 'int') {
						$value = $value !== null ? \intval($value) : $value;
					} elseif ($type === 'float') {
						$value = $value !== null ? NumbersHelper::strtoFloat($value) : $value;
					}
					
					try {
						$object->$key = $value;
						$updateKeys[] = $key;
					} catch (\Exception $e) {
					}
				}

				if (\count($updateKeys) > 0) {
					$object->updateAll($updateKeys);
				}

				foreach ($localRelations as $key => $value) {
					try {
						$object->$key->unrelateAll();
						$object->$key->relate($value);
					} catch (\Exception $e) {
					}
				}
			}

			$this->getPresenter()->flashMessage('Uloženo', 'success');
			$this->getPresenter()->redirect($this->bulkFormDefaultLink ?? 'this');
		};

		return $form;
	}

	public function addColumnInputTime($th, string $name, $setValueExpression = '', $defaultValue = '', ?string $orderExpression = null, array $wrapperAttributes = []): void
	{
		$this->addColumnInput($th, $name, function ($object) {
			$textInput = new TextInput();
			$textInput->setHtmlAttribute('class', 'form-control form-control-sm');
			$textInput->setNullable();
			$textInput->setHtmlType('time');

			return $textInput;
		}, $setValueExpression, $defaultValue, $orderExpression, $wrapperAttributes);
	}

	/**
	 * @param string $name
	 * @param string $destination
	 * @param string|null $caption
	 * @param string|null $buttonClass
	 * @param callable|null $onClick ($presenter, $destination, $ids)
	 */
	public function addBulkAction(string $name, string $destination, ?string $caption = null, ?string $buttonClass = 'btn btn-outline-primary btn-sm', ?callable $onClick = null): SubmitButton
	{
		$submit = $this->getForm()->addSubmit($name, Html::fromHtml($caption))->setHtmlAttribute('class', $buttonClass);

		$submit->onClick[] = function ($button) use ($destination, $onClick): void {
			$ids = $this->getSelectedIds();
			$presenter = $this->getPresenter();

			if ($onClick) {
				$onClick($presenter, $destination, $ids);
			}

			$presenter->redirect($destination, [$ids]);
		};

		return $submit;
	}

	public function render(): void
	{
		$this->template->setTranslator($this->translator);

		parent::render();
	}

	/**
	 * @inheritDoc
	 */
	public function getItemsOnPage(): array
	{
		$items = parent::getItemsOnPage();

		if ($this->onAfterGetItemsOnPage) {
			Arrays::invoke($this->onAfterGetItemsOnPage, $items);
		}

		return $items;
	}

	public static function processCollectionBaseFrom(Collection $source, int|null $onPage = null, int $page = 1, bool $useOrder = true, bool $join = true,): Collection
	{
		$pkName = $source->getRepository()->getStructure()->getPK()->getName();

		$subSelect = $source->getRepository()->many()->setSelect(['this.' . $pkName]);

		$whereStatements = $source->getModifiers()['WHERE'] ?? [];
		$havingStatements = $source->getModifiers()['HAVING'] ?? [];
		$joinStatements = $source->getModifiers()['JOIN'] ?? [];
		$selectStatements = $source->getModifiers()['SELECT'] ?? [];
		$aliases = $source->getAliases();
		$subSelectJoinStatements = $subSelect->getModifiers()['JOIN'] ?? [];

		foreach ($selectStatements as $alias => $select) {
			self::joinSubSelectHelper($select, $source, $aliases, $subSelect, $joinStatements, $subSelectJoinStatements);

			$subSelect->select([$alias => $select]);
		}

		if ($useOrder) {
			$orderByStatements = $source->getModifiers()['ORDER BY'] ?? [];

			foreach ($orderByStatements as $key => $direction) {
				if (!\is_string($key)) {
					$key = $direction;
					$direction = 'ASC';
				}

				self::joinSubSelectHelper($key, $source, $aliases, $subSelect, $joinStatements, $subSelectJoinStatements);

				foreach ($selectStatements as $alias => $select) {
					if ($alias === $key) {
						$found = false;

						foreach (\array_keys($subSelect->getModifiers()['SELECT']) as $subSelectAlias) {
							if ($subSelectAlias === $key) {
								$found = true;

								break;
							}
						}

						if (!$found) {
							$subSelect->select([$alias => $select]);
						}
					}
				}

				$subSelect->orderBy([$key => $direction]);
			}
		}

		foreach ($whereStatements as $value) {
			self::joinSubSelectHelper($value, $source, $aliases, $subSelect, $joinStatements, $subSelectJoinStatements);

			$subSelect->where($value);
		}

		$having = null;

		foreach ($havingStatements as $value) {
			self::joinSubSelectHelper($value, $source, $aliases, $subSelect, $joinStatements, $subSelectJoinStatements);

			$having .= "$value ";
		}

		if ($onPage) {
			$subSelect->setPage($page, $onPage);
		}

		if ($join) {
			$source->join(['sub' => $subSelect], "this.$pkName = sub.$pkName", type: 'INNER');
		}

		$subSelect->setGroupBy(['this.' . $pkName], $having);

		return $subSelect;
	}

	public static function joinSubSelectHelper(string $value, ICollection $collection, array $aliases, Collection $subSelect, array $joinStatements, array &$subSelectJoinStatements): void
	{
		foreach ($aliases as $alias => $type) {
			// If alias is THIS, just do simple where
			if ($alias === 'this') {
				continue;
			}

			// @TODO Currently is only supported JOIN
			if ($type !== 'JOIN') {
				continue;
			}

			// Find join in base collection
			$join = Arrays::first(\array_filter($joinStatements, function (array $value) use ($alias): bool {
				return isset($value[1][$alias]);
			}));

			$table = $join[1][$alias];

			// If join not found in base collection -> fatal error
			if (!$join) {
				throw new \Exception("Unable to join WHERE '$value' with TABLE '$alias' to subquery!");
			}

			// Find if current alias is used in where/order
			if (!Strings::contains($value, "$table.") && !Strings::contains($value, "$alias.")) {
				continue;
			}

			// Search in subselect if join already exists
			$subSelectJoin = Arrays::first(\array_filter($subSelectJoinStatements, function (array $value) use ($alias): bool {
				return isset($value[1][$alias]);
			}));

			// If exists, nothing to be done
			if ($subSelectJoin) {
				continue;
			}

			$subSelectJoinStatements[] = $join;

			// First join any needed tables of found JOIN
			self::joinSubSelectHelper($join[2], $collection, $aliases, $subSelect, $joinStatements, $subSelectJoinStatements);

			// Join it to sub select
			$subSelect->join($join[1], $join[2], [], $join[0]);
		}
	}

	protected function createComponentFilterForm(): \Nette\Application\UI\Form
	{
		$form = $this->formFactory->create();
		$this->makeFilterForm($form);

		return $form;
	}
}
