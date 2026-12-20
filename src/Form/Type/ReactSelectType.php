<?php

namespace NetBull\CoreBundle\Form\Type;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use NetBull\HashidsBundle\Form\DataTransformer\HashToIdTransformer;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\LogicException;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\EventListener\ResizeFormListener;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PropertyAccess\PropertyAccess;

/**
 * An entity reference that arrives as the { value, label } option of a React select, where
 * "value" is the hash of the entity's id. With "multiple" the field takes a list of options.
 *
 * The hashes are turned into ids by the HashToIdTransformer of netbull/hashids-bundle. Where
 * "choice_value" names another property than "id", the value of an option is that property
 * as it is, and nothing is hashed.
 */
class ReactSelectType extends AbstractType
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ?HashToIdTransformer $hashToId = null,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Only the id is hashed: another "choice_value" is the value of an option as it is
        $isHashed = 'id' === $options['choice_value'];
        if ($isHashed && null === $this->hashToId) {
            throw new LogicException('ReactSelectType needs netbull/hashids-bundle 7.2 or later: its HashToIdTransformer turns the hashes into ids.');
        }
        $hashToId = $isHashed ? $this->hashToId : null;

        if ($options['multiple']) {
            // Every option of the list is a field like this one. The constraints of the list,
            // and what places the list in its own parent, are not handed down to them.
            $entryOptions = $options;
            unset(
                $entryOptions['constraints'],
                $entryOptions['data'],
                $entryOptions['mapped'],
                $entryOptions['property_path'],
                $entryOptions['getter'],
                $entryOptions['setter'],
            );
            $entryOptions['multiple'] = false;

            $builder->addEventSubscriber(new ResizeFormListener(self::class, $entryOptions, true, true, true));

            return;
        }

        $builder
            ->add('value', TextType::class)
            ->add('label', TextType::class);

        // An option that arrives as null would leave "value" and "label" not submitted, and
        // with submit($data, false) the field would keep its entity. An emptied select is
        // given an empty option instead.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $event): void {
            if (!$event->getData()) {
                $event->setData(['value' => null, 'label' => null]);
            }
        });

        $accessor = PropertyAccess::createPropertyAccessor();
        $builder->addViewTransformer(new CallbackTransformer(
            function (mixed $entity) use ($options, $accessor, $hashToId): ?array {
                if (empty($entity)) {
                    return null;
                }

                // A text is always the path of a property, also when a function has the same
                // name ("date", "system"); only a closure or another callable is called.
                $choiceLabel = $options['choice_label'];
                $label = null;
                if (null === $choiceLabel) {
                    $label = (string) $entity;
                } elseif ($choiceLabel) {
                    $label = !is_string($choiceLabel) && is_callable($choiceLabel)
                        ? $choiceLabel($entity)
                        : $accessor->getValue($entity, $choiceLabel);
                }

                $value = $accessor->getValue($entity, $options['choice_value']);

                return [
                    'value' => null !== $hashToId ? $hashToId->transform($value) : $value,
                    'label' => $label,
                ];
            },
            function (mixed $option) use ($options, $hashToId): ?object {
                if (empty($option) || empty($option['value'])) {
                    return null;
                }

                // The hash becomes the id here and not in the field "value", so that a value
                // the transformer refuses is an error of this field, with its "invalid_message".
                $value = null !== $hashToId ? $hashToId->reverseTransform($option['value']) : $option['value'];

                $repository = $this->em->getRepository($options['class']);
                if ($options['query_builder']) {
                    // The entity is looked for among those the query allows and nowhere else.
                    /** @var QueryBuilder $qb */
                    $qb = $options['query_builder']($repository);
                    $qb->andWhere($qb->expr()->eq($qb->getRootAliases()[0] . '.' . $options['choice_value'], ':reactSelectValue'))
                        ->setParameter('reactSelectValue', $value);
                    $entity = $qb->getQuery()->getOneOrNullResult();
                } elseif (null !== $hashToId) {
                    $entity = $repository->find($value);
                } else {
                    $entity = $repository->findOneBy([$options['choice_value'] => $value]);
                }

                // An option that stands for no entity the field may take does not pass for an
                // emptied select: the field is invalid.
                if (null === $entity) {
                    throw new TransformationFailedException(sprintf('No %s can be taken for the option "%s".', $options['class'], $option['value']));
                }

                return $entity;
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['class']);
        $resolver->setDefaults([
            'compound' => true,
            'multiple' => false,
            'choice_value' => 'id',
            'choice_label' => null,
            'query_builder' => null,
            'allow_extra_fields' => true,
            // The field is one field to its form, though it is made of two: its errors stay
            // with it and do not go up to the form.
            'error_bubbling' => false,
        ]);
        $resolver->setAllowedTypes('class', 'string');
    }
}
