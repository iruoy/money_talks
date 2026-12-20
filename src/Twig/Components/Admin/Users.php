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
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\Pagination\LiveComponent\ComponentWithPaginationTrait;
use Symfony\UX\Pagination\PaginationBuilder;
use Symfony\UX\Pagination\PaginatorInterface;

#[AsLiveComponent('Admin:Users')]
final class Users
{
    use ComponentWithPaginationTrait;
    use DefaultActionTrait;

    #[LiveProp(writable: true, onUpdated: 'resetPage', url: true)]
    public string $search = '';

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
        private readonly PaginatorInterface $paginator,
        private readonly AccountManager $accounts,
        private readonly FormFactoryInterface $forms,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function setPage(int $page): void
    {
        $this->page = max(1, $page);
    }

    protected function createPagination(): PaginationBuilder
    {
        $query = $this->users->createQueryBuilder('u');
        if ('' !== trim($this->search)) {
            $query->where('LOCATE(LOWER(:search), LOWER(u.username)) > 0')
                ->setParameter('search', trim($this->search));
        }

        return $this->paginator->query($query->orderBy('u.username', \SortDirection::Ascending))
            ->perPage(10)
            ->discardQueryString()
            ->queryParameters('' === $this->search ? [] : ['search' => $this->search]);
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
            $this->error = $this->translator->trans('User account not found.');
            $this->cancel();

            return;
        }

        foreach ($fields as $name => $value) {
            if (!\is_string($value) || (in_array($name, ['active', 'admin', 'confirm'], true) && '1' !== $value)) {
                $this->error = $this->translator->trans('Invalid account details.');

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
            if ($this->page > 1 && $this->getPagination()->isOutOfRange()) {
                $this->previousPage();
            }
        } catch (\InvalidArgumentException $exception) {
            $this->error = $this->translator->trans($exception->getMessage());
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
        } else {
            $builder->add('confirm', CheckboxType::class, [
                'label' => 'Confirm permanent deletion',
                'constraints' => [new IsTrue(message: 'Confirm this action to continue.')],
            ]);
        }

        return $builder->getForm();
    }
}
