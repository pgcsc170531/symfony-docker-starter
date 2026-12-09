<?php

namespace App\Form;

use App\Entity\Tenant\School;
use App\Service\Results\ReportCardPresentation;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * How the school's report card looks.
 *
 * Position is a policy with a level rule ("hide for Nursery and Primary"),
 * layout and watermark are single answers for the whole school. The choices
 * come from ReportCardPresentation, which is also what resolves them when the
 * card is built — the form cannot offer an option the renderer does not know.
 */
final class ReportCardSettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('reportPositionMode', ChoiceType::class, [
                'label' => 'Position in class',
                'choices' => ReportCardPresentation::positionModes(),
                'help' => 'A class rank is optional. Schools that do not publish one for their '
                    . 'youngest pupils can hide it by class level; the marks and average still print.',
            ])
            ->add('reportLayout', ChoiceType::class, [
                'label' => 'Printed layout',
                'choices' => ReportCardPresentation::layouts(),
                'expanded' => true,
                'help' => 'Applies to the PDF parents download and print. The on-screen card adapts to the phone either way.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => School::class]);
    }
}
