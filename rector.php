<?php

declare(strict_types=1);

/*
 * This file is part of the GesdinetJWTRefreshTokenBundle package.
 *
 * (c) Gesdinet <http://www.gesdinet.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Rector\CodeQuality\Rector\Class_\InlineConstructorDefaultToPropertyRector;
use Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector;
use Rector\PHPUnit\CodeQuality\Rector\MethodCall\WithCallbackIdenticalToStandaloneAssertsRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;
use Rector\TypeDeclaration\Rector\StmtsAwareInterface\SafeDeclareStrictTypesRector;
use Rector\ValueObject\PhpVersion;

/*
 * Rector for the bundle's own code.
 *
 * Not to be confused with `rector/sets/`, which is what an application imports to upgrade *from* an
 * older version of this bundle. This file is the other direction: keeping this codebase idiomatic
 * for the PHP it claims to need.
 *
 * Run it before opening a pull request:
 *
 *     bin/rector process --dry-run    # read the diff first
 *     bin/rector process
 *
 * It is expected to find nothing on a clean checkout. When it does find something, that is the
 * point — read the diff rather than applying it blind, because the rules below are chosen for a
 * library and a library has callers.
 */
return RectorConfig::configure()
    ->withPaths([
        __DIR__.'/src',
        __DIR__.'/tests',
        __DIR__.'/config',
        // rector/sets is deliberately left out. Those files are consumer-facing configuration, read
        // by people deciding whether to trust them, and the comments in them carry more than the
        // code does. Nothing should tidy them but a person.
    ])
    // Picks up this file itself, and anything else that lands at the root
    ->withRootFiles()
    ->withParallel(timeoutSeconds: 120, maxNumberOfProcess: 4, jobSize: 10)
    // From composer.json, which asks for ^8.4. Pinned rather than detected so that running this on
    // a newer PHP does not quietly rewrite the code into something the minimum cannot parse
    ->withPhpVersion(PhpVersion::PHP_84)
    ->withPhpSets(php84: true)
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        typeDeclarationDocblocks: true,
        privatization: true,
        instanceOf: true,
        earlyReturn: true,
        phpunitCodeQuality: true,
        doctrineCodeQuality: true,
        symfonyCodeQuality: true,
    )
    ->withSkip([
        // Both analysers already run at their strictest here, so these sets are a second opinion
        // rather than a source of truth. What follows is where that second opinion is wrong for
        // this project.

        // This file configures the run; it is not part of the codebase being tidied.
        __DIR__.'/rector.php',

        // php-cs-fixer owns `declare(strict_types=1)`. This rule adds it only where it can prove
        // nothing relies on coercion, which is the careful answer and leaves the codebase split
        // between files that have it and files that do not. Having one tool apply it everywhere is
        // the clearer outcome, and leaving both enabled is how the two end up undoing each other.
        SafeDeclareStrictTypesRector::class,

        // The constructors of the listeners and managers take arguments the container fills and
        // some that exist only so an application can pass something else. An argument that nothing
        // inside the bundle reads is not an unused one; removing it breaks every caller.
        RemoveUnusedPromotedPropertyRector::class,

        // It rewrites `@return T` on a generic helper into the one class it happens to see, which
        // is what delegateOrFail() has a `@template` for: the whole point is that the return type
        // follows the interface asked for. Narrowing it there loses the callers' type safety.
        NarrowObjectReturnTypeRector::class,

        // `null !== $token` becomes `$token instanceof Some\Fully\Qualified\Name`, which is longer,
        // drags a FQN into the middle of a condition, and says less than the null check it replaces:
        // the question really being asked is whether there is one.
        //
        // This was FlipTypeControlToUseExclusiveTypeRector until Rector deprecated that name and
        // moved the same behaviour here. Renamed rather than reconsidered.
        ExplicitNullableObjectInstanceRector::class,

        // The private static helpers are static on purpose. `self::hash()` and `self::key()` touch
        // no state and are marked `@psalm-pure`, which is exactly what being static asserts; turning
        // them into `$this->` calls throws that away for no gain.
        LocallyCalledStaticMethodToNonStaticRector::class,

        // ChangeOrIfContinueToMultiContinueRector used to be skipped here, and was dropped from the
        // list once Rector deprecated it and stopped registering it: a skip for a rule that cannot
        // fire is reported as dead configuration. The reason is kept in case it comes back under
        // another name, as the rule above did. It split `if ($a || $b || $c) { continue; }` into
        // three ifs and three continues, where each guard is one thought and splitting it makes the
        // reader reassemble what the condition already said.

        // The cookie defaults are merged in the constructor body on purpose: the array arrives
        // partial from configuration and the merge is what fills it in.
        InlineConstructorDefaultToPropertyRector::class => [
            __DIR__.'/src/EventListener/AttachRefreshTokenOnSuccessListener.php',
        ],

        // PHPUnit 13 requires Callback::matches() to return bool, whereas this rule rewrites it to : void.
        WithCallbackIdenticalToStandaloneAssertsRector::class,

        // Fixtures exist to be odd. A token class without an identifier, a repository implementing
        // only the base interface — each one is a shape the bundle has to cope with, and "tidying"
        // them removes the thing they were written to prove.
        __DIR__.'/tests/Functional/Fixtures',
    ]);
