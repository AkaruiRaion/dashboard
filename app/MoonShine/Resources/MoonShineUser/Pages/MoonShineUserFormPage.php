<?php

declare(strict_types=1);

namespace App\MoonShine\Resources\MoonShineUser\Pages;

use App\Models\Division;
use App\Models\MoonshineUser;
use App\MoonShine\Resources\Division\DivisionResource;
use App\MoonShine\Resources\MoonShineUser\MoonShineUserResource;
use App\MoonShine\Resources\MoonShineUserRole\MoonShineUserRoleResource;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use MoonShine\Contracts\Core\TypeCasts\DataWrapperContract;
use MoonShine\Contracts\UI\ComponentContract;
use MoonShine\Contracts\UI\FieldContract;
use MoonShine\Laravel\Fields\Relationships\BelongsTo;
use MoonShine\Laravel\Models\MoonshineUserRole;
use MoonShine\Laravel\Pages\Crud\FormPage;
use MoonShine\UI\Components\Collapse;
use MoonShine\UI\Components\Layout\Box;
use MoonShine\UI\Components\Layout\Flex;
use MoonShine\UI\Components\Tabs;
use MoonShine\UI\Components\Tabs\Tab;
use MoonShine\UI\Fields\Date;
use MoonShine\UI\Fields\Email;
use MoonShine\UI\Fields\ID;
use MoonShine\UI\Fields\Image;
use MoonShine\UI\Fields\Password;
use MoonShine\UI\Fields\PasswordRepeat;
use MoonShine\UI\Fields\Text;

/**
 * @extends FormPage<MoonShineUserResource, MoonshineUser>
 */
final class MoonShineUserFormPage extends FormPage
{
    /**
     * @return list<ComponentContract|FieldContract>
     */
    protected function fields(): iterable
    {
        $isLdap = $this->getItem()?->auth_source === 'ldap';

        return [
            Box::make([
                Tabs::make([
                    Tab::make(__('moonshine::ui.resource.main_information'), [
                        ID::make(),

                        Text::make('Логин', 'login')
                            ->required()
                            ->readonly($isLdap)
                            ->canApply(static fn (): bool => ! $isLdap),

                        BelongsTo::make(
                            'Роль',
                            'moonshineUserRole',
                            formatted: static fn (MoonshineUserRole $model) => $model->name,
                            resource: MoonShineUserRoleResource::class,
                        )
                            ->required()
                            ->default(MoonshineUser::ROLE_VIEWER)
                            ->valuesQuery(static fn (Builder $q) => $q->select(['id', 'name'])->whereIn('id', array_keys(MoonshineUser::ROLES))),

                        Flex::make([
                            Text::make(__('moonshine::ui.resource.name'), 'name')
                                ->required()
                                ->readonly($isLdap)
                                ->canApply(static fn (): bool => ! $isLdap),

                            Email::make(__('moonshine::ui.resource.email'), 'email')
                                ->required(! $isLdap)
                                ->readonly($isLdap)
                                ->canApply(static fn (): bool => ! $isLdap),
                        ]),

                        BelongsTo::make(
                            'Подразделение',
                            'division',
                            formatted: static fn (Division $model): string => $model->name ?? '',
                            resource: DivisionResource::class,
                        )
                            ->nullable()
                            ->required()
                            ->searchable()
                            ->valuesQuery(static fn (Builder $query) => $query->select(['id', 'name'])->orderBy('name')),

                        Image::make(__('moonshine::ui.resource.avatar'), 'avatar')
                            ->disk(moonshineConfig()->getDisk())
                            ->dir(moonshineConfig()->getUserAvatarsDir())
                            ->allowedExtensions(['jpg', 'png', 'jpeg', 'gif']),

                        Date::make(__('moonshine::ui.resource.created_at'), 'created_at')
                            ->format('d.m.Y')
                            ->default(now()->toDateTimeString()),
                    ])->icon('user-circle'),

                    Tab::make(__('moonshine::ui.resource.password'), [
                        Collapse::make(__('moonshine::ui.resource.change_password'), [
                            Password::make(__('moonshine::ui.resource.password'), 'password')
                                ->customAttributes(['autocomplete' => 'new-password'])
                                ->canApply(static fn (): bool => ! $isLdap)
                                ->eye(),

                            PasswordRepeat::make(__('moonshine::ui.resource.repeat_password'), 'password_confirmation')
                                ->customAttributes(['autocomplete' => 'confirm-password'])
                                ->eye(),
                        ])->icon('lock-closed'),
                    ])->icon('lock-closed')->canSee(static fn (): bool => ! $isLdap),
                ]),
            ]),
        ];
    }

    protected function rules(DataWrapperContract $item): array
    {
        $isLdap = $item->getOriginal()->auth_source === 'ldap';

        return [
            'login' => [
                'required',
                'string',
                'max:190',
                Rule::unique($item->getOriginal()::class)->ignoreModel($item->getOriginal()),
            ],
            'name' => 'required',
            'moonshine_user_role_id' => ['required', 'integer', Rule::in(array_keys(MoonshineUser::ROLES)), Rule::exists(MoonshineUserRole::class, 'id')],
            'division_id' => ['required', 'integer', Rule::exists(Division::class, 'id')],
            'email' => [
                'sometimes',
                'bail',
                $isLdap ? 'nullable' : 'required',
                'email',
                Rule::unique($item->getOriginal()::class)->ignoreModel($item->getOriginal()),
            ],
            'avatar' => ['sometimes', 'nullable', 'image', 'mimes:jpeg,jpg,png,gif'],
            'password' => $isLdap ? ['prohibited'] : [
                ...$item->getKey() !== null ? ['sometimes', 'nullable'] : ['required'],
                PasswordRule::defaults(),
                'confirmed',
            ],
            'auth_source' => ['prohibited'],
            'ldap_guid' => ['prohibited'],
            'ldap_domain' => ['prohibited'],
        ];
    }
}
