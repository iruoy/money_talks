<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\AccountManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent('Admin:Users')]
final class Users
{
    use DefaultActionTrait;

    private const int PAGE_SIZE = 10;

    #[LiveProp(writable: true, onUpdated: 'resetPage')]
    public string $search = '';

    #[LiveProp]
    public int $page = 1;

    #[LiveProp]
    public ?string $operation = null;

    #[LiveProp]
    public ?int $userId = null;

    public ?string $error = null;
    public ?string $notice = null;

    /** @var array<string, string>|null */
    private ?array $retry = null;

    public function __construct(
        private readonly UserRepository $users,
        private readonly AccountManager $accounts,
        private readonly FormFactoryInterface $forms,
        private readonly Security $security,
    ) {
    }

    public function resetPage(): void
    {
        $this->page = 1;
    }

    #[LiveAction]
    public function goTo(#[LiveArg] int $page): void
    {
        $this->page = max(1, $page);
    }

    /** @return array{users: list<User>, page: int, pages: int} */
    public function getResults(): array
    {
        $query = $this->users->createQueryBuilder('u');
        if ('' !== trim($this->search)) {
            $query->where('LOCATE(LOWER(:search), LOWER(u.username)) > 0')
                ->setParameter('search', trim($this->search));
        }
        $total = (int) (clone $query)->select('COUNT(u.id)')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($this->page, $pages);
        $users = $query->orderBy('u.username', \SortDirection::Ascending)
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE)
            ->getQuery()->getResult();

        return ['users' => $users, 'page' => $page, 'pages' => $pages];
    }

    #[LiveAction]
    public function create(): void
    {
        $this->operation = 'create';
        $this->userId = null;
    }

    #[LiveAction]
    public function edit(#[LiveArg] int $id): void
    {
        $this->operation = 'edit';
        $this->userId = $id;
    }

    #[LiveAction]
    public function confirmDelete(#[LiveArg] int $id): void
    {
        $this->operation = 'delete';
        $this->userId = $id;
    }

    #[LiveAction]
    public function cancel(): void
    {
        $this->operation = null;
        $this->userId = null;
        $this->retry = null;
    }

    public function getTarget(): ?User
    {
        return null === $this->userId ? null : $this->users->find($this->userId);
    }

    public function getFormView(): FormView
    {
        return $this->buildForm($this->getTarget())->createView();
    }

    /** @param array<string, mixed> $fields */
    #[LiveAction]
    public function save(#[LiveArg, \SensitiveParameter] array $fields): void
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof User) {
            throw new AccessDeniedException();
        }

        $user = $this->getTarget();
        if ('create' !== $this->operation && !$user instanceof User) {
            $this->error = 'User account not found.';
            $this->cancel();

            return;
        }

        foreach ($fields as $name => $value) {
            if (!\is_string($value) || (in_array($name, ['active', 'admin', 'confirm'], true) && '1' !== $value)) {
                $this->error = 'Invalid account details.';

                return;
            }
        }

        $form = $this->buildForm($user);
        $form->submit($fields);
        // A submitted FormView still holds the password in its normalized data.
        $this->retry = array_intersect_key($fields, array_flip(['username', 'email', 'active', 'admin']));
        if (!$form->isValid()) {
            $this->error = $form->getErrors(true)->current()->getMessage();

            return;
        }

        /** @var array{username: string, email: ?string, password: ?string, admin: bool, active: bool} $data */
        $data = $form->getData();
        try {
            if (!$user instanceof User) {
                $this->accounts->create($data['username'], $data['password'] ?? '', $data['email'], $data['admin'], $data['active']);
                $this->notice = 'User created.';
            } elseif ('delete' === $this->operation) {
                $this->accounts->delete($user, $actor);
                $this->notice = 'User deleted.';
            } else {
                $this->accounts->edit($user, $actor, $data['username'], $data['email'], $data['admin'], $data['active'], $data['password']);
                $this->notice = 'User updated.';
            }
            $this->cancel();
        } catch (\InvalidArgumentException $exception) {
            $this->error = $exception->getMessage();
        }
    }

    /** @return FormInterface<mixed> */
    private function buildForm(?User $user): FormInterface
    {
        $builder = $this->forms->createNamedBuilder('', FormType::class, null, [
            'csrf_token_id' => 'admin_user_'.$this->operation.'_'.$this->userId,
        ]);
        if ('delete' !== $this->operation) {
            $builder
                ->add('username', TextType::class, [
                    'data' => $this->retry['username'] ?? $user?->getUserIdentifier(),
                    'constraints' => [new NotBlank(message: 'Enter a username.')],
                ])
                ->add('email', EmailType::class, [
                    'data' => $this->retry['email'] ?? $user?->getEmail(),
                    'required' => false,
                    'label' => 'Recovery email',
                ])
                ->add('password', PasswordType::class, [
                    'required' => !$user instanceof User,
                    'constraints' => $user instanceof User ? [] : [new NotBlank(message: 'Enter a password.')],
                    'attr' => ['autocomplete' => 'new-password'],
                    'help' => $user instanceof User ? 'Leave blank to keep the current password.' : null,
                ])
                ->add('admin', CheckboxType::class, [
                    'label' => 'Administrator',
                    'data' => null === $this->retry ? in_array('ROLE_ADMIN', $user?->getRoles() ?? [], true) : isset($this->retry['admin']),
                    'required' => false,
                ])
                ->add('active', CheckboxType::class, [
                    'data' => null === $this->retry ? $user?->isActive() ?? true : isset($this->retry['active']),
                    'required' => false,
                ]);
        }
        if ($user instanceof User) {
            $builder->add('confirm', CheckboxType::class, [
                'label' => 'delete' === $this->operation ? 'Confirm permanent deletion' : 'Confirm account changes',
                'constraints' => [new IsTrue(message: 'Confirm this action to continue.')],
            ]);
        }

        return $builder->getForm();
    }
}
