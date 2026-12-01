<?php

declare(strict_types=1);

namespace Admin;

use Nette\Forms\Control;
use Security\DB\Account;

class FormValidators
{
	/**
	 * Validators are passed to addRule(), which nette/forms 3.2 types as callable(Control, mixed): bool — a narrower
	 * parameter type fails PHPStan there, so the argument is narrowed inside.
	 * @param \Security\DB\Account $account
	 */
	public static function checkOldPassword(Control $control, mixed $account): bool
	{
		if ($control->getValue() === '') {
			return true;
		}
		
		if (!$account instanceof Account) {
			throw new \InvalidArgumentException('checkOldPassword expects ' . Account::class . ' as the rule argument.');
		}
		
		return $account->checkPassword($control->getValue());
	}

	/**
	 * @param array{0: \StORM\Repository<\StORM\Entity>, 1: \StORM\Entity|null} $args
	 */
	public static function checkUniqueCode(Control $input, mixed $args): bool
	{
		if (!\is_array($args)) {
			throw new \InvalidArgumentException('checkUniqueCode expects [repository, existing entity] as the rule argument.');
		}
		
		[$repository, $existingEntity] = $args;

		$entity = $repository->many()->where('this.code', $input->getValue())->first();

		return !$entity || ($existingEntity && $entity->getPK() === $existingEntity->getPK());
	}
}
