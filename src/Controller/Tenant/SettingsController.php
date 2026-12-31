<?php

namespace App\Controller\Tenant;

use App\Entity\Tenant\School;
use App\Form\SchoolSettingsType;
use App\Service\Payment\OnlinePaymentAvailability;
use App\Service\Payments\PlatformPaymentSwitch;
use App\Entity\Landlord\GlobalSetting;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry; // ✅ Already imported
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;

#[Route('/settings')]
// System ▸ Settings is the school's core identity (name, motto, contacts, logo).
// The manual puts the whole System section with the Proprietor / top-level
// administrator — a principal runs operations, not the school's own identity.
#[IsGranted('ROLE_TENANT_SUPER_ADMIN')]
class SettingsController extends AbstractController
{
    #[Route('/general', name: 'app_tenant_settings_general')]
    public function general(
        Request $request, 
        EntityManagerInterface $em, 
        SluggerInterface $slugger,
        ManagerRegistry $doctrine, // ✅ Added this argument here to fix the error
        PlatformPaymentSwitch $platformSwitch,
        OnlinePaymentAvailability $onlinePayments,
    ): Response {
        /** @var \App\Entity\Tenant\User $user */
        $user = $this->getUser();
        
        $tenant = $user->getTenant();

        // A staff Super Admin added later may predate the school link. The tenant
        // database has one school_settings row — use it instead of inventing a
        // second "My Default School" profile for the same school.
        if (!$tenant) {
            $tenant = $em->getRepository(\App\Entity\Tenant\School::class)->findOneBy([]);
            if ($tenant) {
                $user->setSchool($tenant);
                $em->persist($user);
                $em->flush();
            }
        }

        if (!$tenant) {
            $tenant = new \App\Entity\Tenant\School();
            $tenant->setName('My Default School');
            $tenant->setPrimaryColor('#1e40af');
            $tenant->setEmail($user->getEmail());
            
            $em->persist($tenant);
            $user->setSchool($tenant);
            $em->persist($user);
            
            $em->flush();
            $this->addFlash('success', 'A default School profile has been created for you.');
        }

        $form = $this->createForm(SchoolSettingsType::class, $tenant, [
            'online_payment_enabled' => $tenant->acceptsOnlinePayment(),
        ]);

        // Captured before the form binds: what the school's account was on the way
        // in. Once online payment is live, a change here splits the two destinations
        // apart — Paystack keeps paying the old account until Edus re-registers it —
        // so the school has to be told in the same breath as "saved".
        $accountBefore = (string) $tenant->getAccountNumber();
        $bankBefore = (string) $tenant->getBankName();

        $form->handleRequest($request);

        // A rejected upload used to fail in silence: the signature field printed
        // no error, so the school typed a principal name, picked a 1.4 MB phone
        // scan, pressed Save, saw the page come back unchanged and concluded the
        // report card "does not read the settings". Say so instead.
        if ($form->isSubmitted() && !$form->isValid()) {
            $this->addFlash('error', 'Nothing was saved — check the fields marked below. The signature must be a PNG, JPG or WebP picture under 2 MB.');
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $logoFile = $form->get('logoFile')->getData();

            // "Accept online payments" is one switch, not three choices. On keeps
            // an online-only school as it was and otherwise allows online next to
            // transfers; off is offline, full stop.
            $wantsOnline = (bool) $form->get('onlinePaymentEnabled')->getData();
            if ($wantsOnline) {
                if (!$tenant->acceptsOnlinePayment()) {
                    $tenant->setPaymentMethod(School::PAYMENT_BOTH);
                }
            } else {
                $tenant->setPaymentMethod(School::PAYMENT_OFFLINE);
            }

            if ($logoFile) {
                $originalFilename = pathinfo($logoFile->getClientOriginalName(), PATHINFO_FILENAME);
                $safeFilename = $slugger->slug($originalFilename);
                $newFilename = $safeFilename.'-'.uniqid().'.'.$logoFile->guessExtension();

                try {
                    $logoFile->move(
                        $this->getParameter('school_logos_directory'),
                        $newFilename
                    );
                    $tenant->setLogoFilename($newFilename);
                } catch (FileException $e) {
                    $this->addFlash('error', 'Could not upload logo: '.$e->getMessage());
                }
            }

            $signatureFile = $form->get('principalSignatureFile')->getData();
            if ($signatureFile) {
                $directory = $this->getParameter('kernel.project_dir').'/public/uploads/signatures';
                if (!is_dir($directory)) {
                    mkdir($directory, 0775, true);
                }

                try {
                    $newFilename = 'signature-'.uniqid().'.'.$signatureFile->guessExtension();
                    $signatureFile->move($directory, $newFilename);
                    $tenant->setPrincipalSignatureFilename($newFilename);
                } catch (FileException $e) {
                    $this->addFlash('error', 'Could not upload the signature: '.$e->getMessage());
                }
            }

            $em->flush();

            // A settlement account that moved while online payment is live is the one
            // change here that can send money to the wrong bank. Warn instead of
            // silently accepting it.
            if ($tenant->getPaystackSubaccountCode()
                && ((string) $tenant->getAccountNumber() !== $accountBefore
                    || (string) $tenant->getBankName() !== $bankBefore)) {
                $this->addFlash('warning', sprintf(
                    'Saved — but your online payment account has NOT changed. Paystack will keep settling parents’ online payments into %s %s until Edus re-registers it. Tell Edus about this change today.',
                    $bankBefore !== '' ? $bankBefore : 'the previous bank',
                    $accountBefore !== '' ? $accountBefore : 'account'
                ));
            }

            $this->addFlash('success', 'School settings updated successfully!');

            // Switched on, but still nothing a parent can use: say why in the
            // same breath as "saved" rather than letting them hunt for it.
            $blockers = $onlinePayments->blockers($tenant);
            if ($wantsOnline && $blockers !== []) {
                $this->addFlash('warning', 'Saved — but parents still cannot pay online: '
                    . implode(' ', array_column($blockers, 'message')));
            }

            return $this->redirectToRoute('app_tenant_settings_general');
        }

        // Now $doctrine is correctly defined and usable here
        $priceSetting = $doctrine->getManager('landlord')
            ->getRepository(GlobalSetting::class)
            ->findOneBy(['settingKey' => 'sms_price']);
        
        $realPrice = $priceSetting ? $priceSetting->getSettingValue() : '15.00';

        // A filename in the database is not a signature on the paper: the file
        // has to still be on disk (a redeploy or a wiped volume can leave the
        // column pointing at nothing, and Dompdf then prints the name alone —
        // exactly the "signature does not appear" report). Tell the school.
        $signatureFilename = $tenant->getPrincipalSignatureFilename();
        $signatureOnDisk = $signatureFilename !== null
            && is_file(
                $this->getParameter('kernel.project_dir')
                . '/public/uploads/signatures/' . basename($signatureFilename)
            );

        return $this->render('tenant/settings/general.html.twig', [
            'form' => $form->createView(),
            'tenant' => $tenant,
            'smsPrice' => $realPrice,
            'signatureOnDisk' => $signatureOnDisk,
            // So a school is not left wondering why its own "Online" setting
            // does nothing when the platform has switched collection off.
            'platformOnlinePayments' => $platformSwitch->isEnabled(),
            // And when the operator has switched online payment off for THIS
            // school — the school's own choice is preserved, just not live.
            'operatorOnlinePaymentAllowed' => $tenant->isOnlinePaymentAllowed(),
            // And why a switch that is on still gives parents no button.
            'onlinePayment' => [
                'available' => $onlinePayments->isAvailable($tenant),
                'blockers' => $onlinePayments->blockers($tenant),
            ],
        ]);
    }
}