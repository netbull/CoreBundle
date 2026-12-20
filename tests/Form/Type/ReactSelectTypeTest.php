<?php

namespace NetBull\CoreBundle\Tests\Form\Type;

use Composer\InstalledVersions;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\SchemaTool;
use Hashids\Hashids;
use NetBull\CoreBundle\Form\Type\ReactSelectType;
use NetBull\CoreBundle\Tests\Fixtures\Entity\Customer;
use NetBull\HashidsBundle\Form\DataTransformer\HashToIdTransformer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\LogicException;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\OptionsResolver\Exception\MissingOptionsException;
use Symfony\Component\Validator\Validation;

/**
 * The field is used inside a form, as apps use it, and against a real (in-memory) database,
 * so that what a query allows is decided by the query itself.
 */
class ReactSelectTypeTest extends TestCase
{
    private EntityManager $em;

    private Hashids $hashids;

    private Customer $acme;

    private Customer $globex;

    private Customer $closed;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([\dirname(__DIR__, 2) . '/Fixtures/Entity'], true);
        // From ORM 3.4 on PHP 8.4 the entities are lazy objects of the language itself; older
        // combinations still build their own proxies.
        if (\PHP_VERSION_ID >= 80400 && version_compare((string) InstalledVersions::getVersion('doctrine/orm'), '3.4', '>=')) {
            $config->enableNativeLazyObjects(true);
        }

        $this->em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config), $config);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->acme = new Customer(1, 'Acme', 'ACM');
        $this->globex = new Customer(2, 'Globex', 'GLX');
        $this->closed = new Customer(3, 'Closed Ltd', 'CLS', false);
        foreach ([$this->acme, $this->globex, $this->closed] as $customer) {
            $this->em->persist($customer);
        }
        $this->em->flush();

        $this->hashids = new Hashids('a salt for the tests', 20);
    }

    // ------------------------------------------------------------------ one option

    public function testASubmittedOptionGivesTheEntityItsHashStandsFor(): void
    {
        $form = $this->createForm();

        $form->submit(['customer' => $this->option($this->globex)]);

        $this->assertTrue($form->isValid());
        $this->assertSame($this->globex, $form->get('customer')->getData());
    }

    public function testTheLabelAndAnyOtherKeyOfASubmittedOptionDoNotMatter(): void
    {
        $form = $this->createForm();

        $form->submit(['customer' => ['value' => $this->hash($this->globex), 'label' => 'anything at all', 'color' => 'red']]);

        $this->assertTrue($form->isValid());
        $this->assertSame($this->globex, $form->get('customer')->getData());
    }

    public function testTheFormShowsAnEntityAsAnOptionWithTheHashOfItsId(): void
    {
        $form = $this->createForm($this->acme);

        $this->assertSame($this->hash($this->acme), $form->get('customer')->get('value')->getViewData());
        $this->assertSame('Acme', $form->get('customer')->get('label')->getViewData());
    }

    /**
     * An option that stands for no entity is not an emptied select: the field is invalid, with
     * its own "invalid_message", and the error is the field's own.
     */
    public function testAHashThatStandsForNoEntityMakesTheFieldInvalid(): void
    {
        $form = $this->createForm($this->acme, ['invalid_message' => 'Choose a customer.']);

        $form->submit(['customer' => ['value' => $this->hashids->encode(9999), 'label' => 'Nobody']]);

        $this->assertFalse($form->isValid());
        $this->assertNull($form->get('customer')->getData());
        $this->assertSame([['customer', 'Choose a customer.']], $this->errorsOf($form));
    }

    /**
     * The field is made of two fields, but to its form it is one: an error stays with it, so
     * that the form can ask the field whether it is valid.
     */
    public function testAnErrorStaysWithTheFieldAndDoesNotGoUpToTheForm(): void
    {
        $single = $this->createForm(null, [], true);
        $list = $this->createListForm();

        $single->submit(['customer' => ['value' => 'no hash', 'label' => 'Nobody']]);
        $list->submit(['customers' => [['value' => $this->hashids->encode(9999), 'label' => 'Nobody']]]);

        $this->assertFalse($single->get('customer')->isValid());
        $this->assertCount(0, $single->getErrors());
        $this->assertFalse($list->get('customers')->isValid());
        $this->assertCount(0, $list->getErrors());
    }

    /**
     * The house submits with submit($data, false). An option that arrives as null must still
     * clear the field: without the listener its "value" and "label" stay not submitted and
     * the field keeps its entity.
     */
    public function testAnEmptiedSelectClearsTheFieldAlsoWhenMissingFieldsAreKept(): void
    {
        $form = $this->createForm($this->acme);

        $form->submit(['customer' => null], false);

        $this->assertTrue($form->isValid());
        $this->assertSame(['customer' => null, 'note' => 'a note'], $form->getData());
    }

    public function testAFieldThatIsNotSubmittedKeepsItsEntityWhenMissingFieldsAreKept(): void
    {
        $form = $this->createForm($this->acme);

        $form->submit(['note' => 'another note'], false);

        $this->assertTrue($form->isValid());
        $this->assertSame(['customer' => $this->acme, 'note' => 'another note'], $form->getData());
    }

    // ----------------------------------------------------------------------- label

    public function testWithoutAChoiceLabelTheLabelIsTheEntityAsText(): void
    {
        $form = $this->createForm($this->acme, ['choice_label' => null]);

        $this->assertSame('Acme (ACM)', $form->get('customer')->get('label')->getViewData());
    }

    public function testTheLabelCanBeAClosure(): void
    {
        $form = $this->createForm($this->acme, [
            'choice_label' => static fn (Customer $customer): string => strtoupper($customer->getName()),
        ]);

        $this->assertSame('ACME', $form->get('customer')->get('label')->getViewData());
    }

    /**
     * Regression test: a label given as text used to be called when a PHP function had the
     * same name, so "key" ran key($entity) and "system" would have run system($entity).
     */
    public function testALabelGivenAsTextIsAPropertyAlsoWhenAFunctionHasThatName(): void
    {
        $form = $this->createForm($this->acme, ['choice_label' => 'key']);

        $this->assertSame('ACM', $form->get('customer')->get('label')->getViewData());
    }

    // ----------------------------------------------------------------------- query

    public function testWithAQueryOnlyTheEntitiesItAllowsAreFound(): void
    {
        $onlyActive = static fn (EntityRepository $repository): QueryBuilder => $repository->createQueryBuilder('c')
            ->where('c.active = :active')
            ->setParameter('active', true);
        $allowed = $this->createForm(null, ['query_builder' => $onlyActive]);
        $forged = $this->createForm($this->acme, ['query_builder' => $onlyActive]);

        $allowed->submit(['customer' => $this->option($this->globex)]);
        $forged->submit(['customer' => $this->option($this->closed)]);

        $this->assertTrue($allowed->isValid());
        $this->assertSame($this->globex, $allowed->get('customer')->getData());
        $this->assertFalse($forged->isValid());
        $this->assertNull($forged->get('customer')->getData());
        $this->assertSame([['customer', 'This value is not valid.']], $this->errorsOf($forged));
    }

    /**
     * Regression test: the field used to bind its own value as ":id", which replaced a
     * parameter of that name in the query that scopes the field.
     */
    public function testAQueryKeepsItsOwnParameterNamedId(): void
    {
        $allButAcme = fn (EntityRepository $repository): QueryBuilder => $repository->createQueryBuilder('c')
            ->where('c.id <> :id')
            ->setParameter('id', $this->acme->getId());
        $other = $this->createForm(null, ['query_builder' => $allButAcme]);
        $excluded = $this->createForm(null, ['query_builder' => $allButAcme]);

        $other->submit(['customer' => $this->option($this->globex)]);
        $excluded->submit(['customer' => $this->option($this->acme)]);

        $this->assertTrue($other->isValid());
        $this->assertSame($this->globex, $other->get('customer')->getData());
        $this->assertFalse($excluded->isValid());
    }

    // ---------------------------------------------------------------- choice value

    /**
     * Only the id is hashed. Another property that is the value of an option is shown and
     * taken as it is, also where hashids is strict.
     */
    public function testWithAnotherChoiceValueTheOptionCarriesThatPropertyAsItIs(): void
    {
        $shown = $this->createForm($this->acme, ['choice_value' => 'key'], true);
        $submitted = $this->createForm(null, ['choice_value' => 'key'], true);

        $submitted->submit(['customer' => ['value' => 'GLX', 'label' => 'Globex']]);

        $this->assertSame('ACM', $shown->get('customer')->get('value')->getViewData());
        $this->assertTrue($submitted->isValid());
        $this->assertSame($this->globex, $submitted->get('customer')->getData());
    }

    public function testWithAnotherChoiceValueAQueryStillDecidesWhatMayBeTaken(): void
    {
        $onlyActive = static fn (EntityRepository $repository): QueryBuilder => $repository->createQueryBuilder('c')
            ->where('c.active = :active')
            ->setParameter('active', true);
        $allowed = $this->createForm(null, ['choice_value' => 'key', 'query_builder' => $onlyActive]);
        $forged = $this->createForm(null, ['choice_value' => 'key', 'query_builder' => $onlyActive]);

        $allowed->submit(['customer' => ['value' => 'GLX', 'label' => 'Globex']]);
        $forged->submit(['customer' => ['value' => 'CLS', 'label' => 'Closed Ltd']]);

        $this->assertSame($this->globex, $allowed->get('customer')->getData());
        $this->assertFalse($forged->isValid());
    }

    // -------------------------------------------------------------------- multiple

    public function testWithMultipleEveryOptionGivesItsEntity(): void
    {
        $form = $this->createListForm();

        $form->submit(['customers' => [$this->option($this->globex), $this->option($this->acme)]]);

        $this->assertTrue($form->isValid());
        $this->assertSame(['customers' => [$this->globex, $this->acme]], $form->getData());
    }

    public function testWithMultipleTheFormShowsEveryEntityAsAnOption(): void
    {
        $form = $this->createListForm([$this->acme, $this->globex]);

        $this->assertCount(2, $form->get('customers'));
        $this->assertSame($this->hash($this->acme), $form->get('customers')->get('0')->get('value')->getViewData());
        $this->assertSame('Globex', $form->get('customers')->get('1')->get('label')->getViewData());
    }

    public function testWithMultipleAnEmptyListClearsTheField(): void
    {
        $form = $this->createListForm([$this->acme, $this->globex]);

        $form->submit(['customers' => []], false);

        $this->assertTrue($form->isValid());
        $this->assertSame(['customers' => []], $form->getData());
    }

    public function testWithMultipleAHashOnItsOwnIsNotAnOption(): void
    {
        $form = $this->createListForm();

        $form->submit(['customers' => [$this->hash($this->globex)]]);

        $this->assertFalse($form->isValid());
    }

    /**
     * One option the query does not allow makes the list invalid. The error is the option's,
     * with the "invalid_message" of the list.
     */
    public function testWithMultipleAnOptionThatMayNotBeTakenMakesTheListInvalid(): void
    {
        $form = $this->createListForm([], [
            'invalid_message' => 'Choose among the customers that are open.',
            'query_builder' => static fn (EntityRepository $repository): QueryBuilder => $repository->createQueryBuilder('c')
                ->where('c.active = :active')
                ->setParameter('active', true),
        ]);

        $form->submit(['customers' => [$this->option($this->globex), $this->option($this->closed)]]);

        $this->assertFalse($form->isValid());
        $this->assertSame([['1', 'Choose among the customers that are open.']], $this->errorsOf($form));
        $this->assertSame($form->get('customers'), $form->get('customers')->get('1')->getParent());
    }

    /**
     * Regression test: the options of the list used to be handed down whole, so a list that
     * was not mapped had options that were not mapped either, and collected nothing.
     */
    public function testWithMultipleAListThatIsNotMappedStillCollectsItsEntities(): void
    {
        $form = $this->createListForm([], ['mapped' => false]);

        $form->submit(['customers' => [$this->option($this->globex), $this->option($this->acme)]]);

        $this->assertTrue($form->isValid());
        $this->assertSame([$this->globex, $this->acme], $form->get('customers')->getData());
        $this->assertSame(['customers' => []], $form->getData());
    }

    /**
     * Regression test: a list with a property path of its own handed that path down too, and
     * every option was read from it instead of from its place in the list.
     */
    public function testWithMultipleAListCanHaveAPropertyPathOfItsOwn(): void
    {
        $form = $this->factory()->createBuilder(FormType::class, ['chosen' => [$this->acme]])
            ->add('customers', ReactSelectType::class, [
                'class' => Customer::class,
                'choice_label' => 'name',
                'multiple' => true,
                'property_path' => '[chosen]',
            ])
            ->getForm();
        $shown = $form->get('customers')->get('0')->get('value')->getViewData();

        $form->submit(['customers' => [$this->option($this->globex)]]);

        $this->assertSame($this->hash($this->acme), $shown);
        $this->assertTrue($form->isValid());
        $this->assertSame(['chosen' => [$this->globex]], $form->getData());
    }

    // ---------------------------------------------------------------------- strict

    public function testAPlainIdIsTakenForTheIdWhereHashidsIsNotStrict(): void
    {
        $form = $this->createForm();

        $form->submit(['customer' => ['value' => (string) $this->globex->getId(), 'label' => 'Globex']]);

        $this->assertTrue($form->isValid());
        $this->assertSame($this->globex, $form->get('customer')->getData());
    }

    public function testAPlainIdMakesTheFieldInvalidWhereHashidsIsStrict(): void
    {
        $form = $this->createForm(null, [], true);

        $form->submit(['customer' => ['value' => (string) $this->globex->getId(), 'label' => 'Globex']]);

        $this->assertFalse($form->isValid());
        $this->assertNull($form->get('customer')->getData());
        $this->assertSame([['customer', 'This value is not valid.']], $this->errorsOf($form));
    }

    public function testAHashIsTakenAsBeforeWhereHashidsIsStrict(): void
    {
        $form = $this->createForm(null, [], true);

        $form->submit(['customer' => $this->option($this->globex)]);

        $this->assertTrue($form->isValid());
        $this->assertSame($this->globex, $form->get('customer')->getData());
    }

    // ---------------------------------------------------------------------- set-up

    public function testWithoutTheHashidsBundleTheFieldSaysWhatItNeeds(): void
    {
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new PreloadedExtension([new ReactSelectType($this->em)], []))
            ->getFormFactory();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('netbull/hashids-bundle');

        $factory->createBuilder()
            ->add('customer', ReactSelectType::class, ['class' => Customer::class])
            ->getForm();
    }

    public function testWithAnotherChoiceValueTheHashidsBundleIsNotNeeded(): void
    {
        $form = Forms::createFormFactoryBuilder()
            ->addExtension(new PreloadedExtension([new ReactSelectType($this->em)], []))
            ->getFormFactory()
            ->createBuilder()
            ->add('customer', ReactSelectType::class, ['class' => Customer::class, 'choice_value' => 'key'])
            ->getForm();

        $form->submit(['customer' => ['value' => 'GLX', 'label' => 'Globex']]);

        $this->assertSame($this->globex, $form->get('customer')->getData());
    }

    public function testTheClassOfTheEntityIsRequired(): void
    {
        $this->expectException(MissingOptionsException::class);

        $this->factory()->createBuilder()
            ->add('customer', ReactSelectType::class)
            ->getForm();
    }

    // --------------------------------------------------------------------- helpers

    private function factory(bool $strict = false): FormFactoryInterface
    {
        $type = new ReactSelectType($this->em, new HashToIdTransformer($this->hashids, $strict));

        return Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->addExtension(new PreloadedExtension([$type], []))
            ->getFormFactory();
    }

    /**
     * A form with the field "customer" and a plain field beside it.
     */
    private function createForm(?Customer $customer = null, array $options = [], bool $strict = false): FormInterface
    {
        return $this->factory($strict)->createBuilder(FormType::class, ['customer' => $customer, 'note' => 'a note'])
            ->add('customer', ReactSelectType::class, $options + ['class' => Customer::class, 'choice_label' => 'name'])
            ->add('note')
            ->getForm();
    }

    /**
     * A form with the list field "customers".
     *
     * @param Customer[] $customers
     */
    private function createListForm(array $customers = [], array $options = []): FormInterface
    {
        return $this->factory()->createBuilder(FormType::class, ['customers' => $customers])
            ->add('customers', ReactSelectType::class, $options + [
                'class' => Customer::class,
                'choice_label' => 'name',
                'multiple' => true,
            ])
            ->getForm();
    }

    /**
     * Every error of the form: the name of the field it comes from, and its message.
     *
     * @return list<array{string, string}>
     */
    private function errorsOf(FormInterface $form): array
    {
        $errors = [];
        foreach ($form->getErrors(true, true) as $error) {
            $errors[] = [$error->getOrigin()->getName(), $error->getMessage()];
        }

        return $errors;
    }

    private function hash(Customer $customer): string
    {
        return $this->hashids->encode($customer->getId());
    }

    private function option(Customer $customer): array
    {
        return ['value' => $this->hash($customer), 'label' => $customer->getName()];
    }
}
