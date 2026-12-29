<?php

namespace App\Tests\Entity;

use App\Entity\Collections;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class ValidationTest extends TestCase
{
    #[DataProvider('values')]
    public function testFormInputRules(string $class, string $property, string $value, bool $valid): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        self::assertSame($valid, \count($validator->validatePropertyValue($class, $property, $value)) === 0);
    }

    public static function values(): iterable
    {
        yield [User::class, 'username', 'Zoé_99 b.-', true];
        yield [User::class, 'username', '', false];
        yield [User::class, 'username', 'a/b', false];
        yield [User::class, 'username', '..', false];
        yield [User::class, 'username', str_repeat('a', 181), false];
        yield [User::class, 'email', 'a@b.co', true];
        yield [User::class, 'email', 'nope', false];
        yield [Collections::class, 'name', 'Films', true];
        yield [Collections::class, 'name', '', false];
        yield [Collections::class, 'name', str_repeat('a', 256), false];
    }
}
