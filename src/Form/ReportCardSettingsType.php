<?php

namespace App\Form;

use App\Entity\Tenant\School;
use App\Service\Results\ReportCardPresentation;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File as FileConstraint;

/**
 * How the school's report card looks.
 *
 * Everything here is one answer for the whole school, except position, which is
 * a switch *and* a policy: the switch (on by default) says whether a rank is
 * printed at all, the mode refines where it may appear — many schools print a
 * rank for JSS 2 and refuse one for Nursery 1.
 *
 * The choices come from ReportCardPresentation, which is also what resolves them
 * when the card is built, so the form cannot offer an option the renderer does
 * not know.
 */
final class ReportCardSettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('reportShowPosition', CheckboxType::class, [
                'label' => 'Show position in class',
                'required' => false,
                'help' => 'On by default. Turn it off and no rank is printed anywhere — the marks, '
                    . 'average and grade still are.',
            ])
            ->add('reportPositionMode', ChoiceType::class, [
                'label' => 'Where a position may be printed',
                'choices' => ReportCardPresentation::positionModes(),
                'help' => 'Only used while "Show position in class" is on. Schools that do not publish a rank '
                    . 'for their youngest children can hide it by class level.',
            ])
            ->add('reportAttendanceMode', ChoiceType::class, [
                'label' => 'Attendance on the card',
                'choices' => ReportCardPresentation::attendanceModes(),
                'help' => 'Register counts attendance sessions taken (morning + afternoon). Manual totals '
                    . 'enables the Manual Attendance menu where a teacher enters days present and absent. '
                    . 'Days in the term prints the term length instead.',
            ])
            ->add('reportLayout', ChoiceType::class, [
                'label' => 'Printed layout',
                'choices' => ReportCardPresentation::layouts(),
                'expanded' => true,
                'help' => 'Applies to the PDF parents download and print. The on-screen card adapts to the phone either way.',
            ])
            // The picture is not a School column: it is stored as a faded PNG by
            // App\Service\Branding\WatermarkImage and only its filename is kept,
            // so the field is unmapped and handled in the settings controller.
            ->add('watermarkFile', FileType::class, [
                'label' => 'Watermark image',
                'mapped' => false,
                'required' => false,
                'help' => 'A crest or stamp to sit faintly in the centre of the card, behind the marks. '
                    . 'Upload the normal, full-strength picture — it is faded for printing automatically.',
                'constraints' => [
                    new FileConstraint(
                        maxSize: '4M',
                        mimeTypes: ['image/png', 'image/jpeg', 'image/webp'],
                        mimeTypesMessage: 'Upload a PNG, JPEG or WebP image.',
                    ),
                ],
            ]);

        if ($options['watermark_uploaded']) {
            $builder->add('removeWatermark', CheckboxType::class, [
                'label' => 'Remove the uploaded watermark',
                'mapped' => false,
                'required' => false,
                'help' => 'The card then falls back to the faint outline of the school logo.',
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => School::class,
            // Only add "remove the watermark" when there is one. A field that the
            // template skips is still rendered by form_end(), and Symfony puts it
            // *after* the submit button — which is how the checkbox ended up
            // hanging below "Save card presentation".
            'watermark_uploaded' => false,
        ]);
    }
}
