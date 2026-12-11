<?php
namespace App\Controller;

use App\Entity\Colleague;
use App\Repository\ColleagueRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;

#[Route('/colleagues')]
class ColleagueController extends AbstractController
{
    public function __construct(
        private ColleagueRepository $repository,
        private EntityManagerInterface $em,
        private string $projectDir,
    ) {}

    #[Route('', name: 'colleagues', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('colleague/index.html.twig', [
            'colleagues' => $this->repository->findAllOrderedByBirthday(),
        ]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $name  = trim((string) $request->request->get('name', ''));
        $month = (int) $request->request->get('birthdate_month', '0');
        $day   = (int) $request->request->get('birthdate_day', '0');

        if ($name === '' || !checkdate($month, $day, 2000)) {
            $this->addFlash('error', 'Name and birthdate (month/day) are required.');
            return $this->back($request);
        }

        $date = new \DateTimeImmutable(sprintf('2000-%02d-%02d', $month, $day));

        $pictureFilename = null;
        $file = $request->files->get('picture');
        if ($file) {
            $slugger  = new AsciiSlugger();
            $safe     = $slugger->slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
            $filename = $safe . '-' . uniqid() . '.' . $file->guessExtension();
            try {
                $file->move($this->projectDir . '/public/images/colleagues', $filename);
                $pictureFilename = $filename;
            } catch (FileException) {
                $this->addFlash('error', 'Failed to upload picture.');
            }
        } else {
            $existing = basename(trim((string) $request->request->get('existing_picture', '')));
            $path     = $this->projectDir . '/public/images/colleagues/' . $existing;
            if ($existing !== '' && file_exists($path)) {
                $pictureFilename = $existing;
            }
        }

        $this->em->persist(new Colleague($name, $date, $pictureFilename));
        $this->em->flush();

        $this->addFlash('success', "{$name} added.");
        return $this->back($request);
    }

    #[Route('/{id}', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request): Response
    {
        if ($request->request->get('_method') !== 'DELETE') {
            return $this->back($request);
        }

        $colleague = $this->repository->find($id);
        if ($colleague) {
            if ($colleague->getPicture()) {
                @unlink($this->projectDir . '/public/images/colleagues/' . $colleague->getPicture());
            }
            $this->em->remove($colleague);
            $this->em->flush();
            $this->addFlash('success', $colleague->getName() . ' removed.');
        }

        return $this->back($request);
    }

    /** Back to where the form was: on the admin page that is its birthday section, not the top */
    private function back(Request $request): Response
    {
        if ($request->request->get('_return_to') === 'admin') {
            return $this->redirectToRoute('app_admin_dashboard', ['_fragment' => 'section-birthday-calendar']);
        }

        return $this->redirectToRoute('colleagues');
    }
}
