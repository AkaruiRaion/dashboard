---
name: moonshine4-development
description: Разработка и ревью ресурсов, CRUD-страниц, фильтров, действий и асинхронных операций административной панели этого проекта на MoonShine 4.
---

Ресурсы и отдельные страницы регистрируются в `app/Providers/MoonShineServiceProvider.php`. Меню находится в `app/MoonShine/Layouts/MoonShineLayout.php`. Для CRUD смотри `app/MoonShine/Resources/EquipmentDivision` и `MoonShineUser`. Поля списка, фильтры, сортировку и правила формы задавай на соответствующей странице. Для выводимых связей проверь eager loading ресурса.

Для назначаемых форм используй ограничения списка и элемента в `DataEntryReportResource`, для публикации — существующие предметные сервисы. Видимость кнопки и пункта меню дополняй проверкой доступа на сервере. Перед массовым действием проверяй выборку и право на каждую запись. Для асинхронных методов 4.21 передавай CSRF-токен даже при GET. Для собственных полей, модальных строк и локальных ресурсов смотри `ModalRows`, его Blade-представление и JS-тесты проекта.

Сверяй PHP/Blade API по [документации 4.x](https://getmoonshine.app/ru/docs/4.x) и установленному `vendor/moonshine/moonshine/src`. Выбирай только относящийся к задаче [справочник FortyFive](references/guidelines/README.md). Этот комплект и пять сценариев основаны на ветке 3.x. Проверяй регистрацию полей, типы аргументов, слоты компонентов и порядок вызова методов по исходникам установленной версии.

Материалы взяты из npm-пакета `@moonshine-software/forty-five@1.3.0` и сверены с [ревизией d6de820](https://github.com/moonshine-software/forty-five/tree/d6de8202ce172d1447c36fe146eba267ee878d53). Сохранены [лицензия](references/LICENSE) и исходные справочники. Для отдельной задачи доступны `$moonshine-field`, `$moonshine-component`, `$moonshine-components`, `$moonshine-layout` и `$moonshine-palettes`.
