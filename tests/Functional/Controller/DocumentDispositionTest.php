<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Entity\{Framework, Promotion, PromotionDocument, User};
use App\Enum\Program;
use App\Service\Admin\PromotionDocumentStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;

/** PDF et HTML s'ouvrent dans le navigateur (HTML isolé par un bac à sable), les autres formats se téléchargent. */
final class DocumentDispositionTest extends WebTestCase
{
    public function testDispositionDependsOnFormat(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $directory = sys_get_temp_dir().'/document-disposition-'.bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($directory);
        $storage = new PromotionDocumentStorage($directory.'/store');
        self::getContainer()->set(PromotionDocumentStorage::class, $storage);
        $suffix = bin2hex(random_bytes(5));
        $framework = (new Framework())->setCode('RNCP-DISP-'.$suffix)->setTitle('Disposition test')->setLevel(7)
            ->setStartAt(new \DateTimeImmutable('2030-09-01'))->setEndAt(new \DateTimeImmutable('2031-08-31'));
        $promotion = (new Promotion())->setProgram(Program::EADL)->setLabel('Disposition '.$suffix)->setFramework($framework)
            ->setStartAt(new \DateTimeImmutable('2030-09-01'))->setEndAt(new \DateTimeImmutable('2031-08-31'));
        $admin = (new User())->setEmail('disp-'.$suffix.'@example.test')->setFullName('Admin test')->setPassword('x')->setRoles(['ROLE_ADMIN']);
        $em->persist($framework); $em->persist($promotion); $em->persist($admin);
        $files = ['visite.html' => '<!DOCTYPE html><p>ok</p>', 'cours.pdf' => '%PDF-1.4', 'histoire.pptx' => "PK\x03\x04", 'liste.xlsx' => "PK\x03\x04"];
        $ids = [];
        try {
            foreach ($files as $name => $content) {
                file_put_contents($directory.'/'.$name, $content);
                $document = new PromotionDocument();
                $document->promotion = $promotion;
                $document->label = $name;
                $document->originalName = $name;
                $document->filename = $storage->store(new File($directory.'/'.$name));
                $em->persist($document);
                $em->flush();
                $ids[$name] = $document->id;
            }
            $client->loginUser($admin);
            foreach (['visite.html' => 'inline', 'cours.pdf' => 'inline', 'histoire.pptx' => 'attachment', 'liste.xlsx' => 'attachment'] as $name => $disposition) {
                $client->request('GET', '/documents/'.$ids[$name]);
                self::assertResponseIsSuccessful();
                $headers = $client->getResponse()->headers;
                self::assertStringStartsWith($disposition, (string) $headers->get('Content-Disposition'), $name);
                self::assertStringContainsString($name, (string) $headers->get('Content-Disposition'));
            }
            $client->request('GET', '/documents/'.$ids['visite.html']);
            $headers = $client->getResponse()->headers;
            self::assertStringStartsWith('text/html', (string) $headers->get('Content-Type'));
            self::assertStringStartsWith('sandbox allow-scripts', (string) $headers->get('Content-Security-Policy'));
            self::assertStringNotContainsString('allow-same-origin', (string) $headers->get('Content-Security-Policy'));
        } finally {
            foreach ($ids as $id) { $doc = $em->find(PromotionDocument::class, $id); if ($doc) $em->remove($doc); }
            $em->flush();
            foreach ([$promotion, $framework, $admin] as $entity) {
                $managed = $em->find($entity::class, $entity->getId());
                if ($managed) $em->remove($managed);
            }
            $em->flush();
            (new Filesystem())->remove($directory);
        }
    }
}
