# modx-agent

Агент для сайта на MODX 2. Отвечает на запросы внутреннего MCP `modx` из Effect Tools.
Роутер, ZoomX и менеджер пакетов не нужны: это папка с PHP-файлами в корне сайта.

Версия 0.4.0: чтение ресурсов, чанков, шаблонов, TV и файлов; создание и изменение ресурсов и чанков;
изменение файлов. Запись выключена, пока её не включили на сайте.

## Установка

1. Скачать архив репозитория и распаковать в корень сайта, чтобы получилось `/modx-agent/index.php`.
   Папку `.git` на сайт не класть.
2. В системных настройках MODX создать `modx_agent.api_key` со случайным ключом не короче 32 символов.
   Для каждого сайта свой ключ.
3. По желанию создать `modx_agent.allowed_ips`: IP сервера Effect Tools, несколько через запятую.
4. Проверить:

```bash
curl -H "Authorization: Bearer КЛЮЧ" "https://site.ru/modx-agent/?action=ping"
```

Ответ:

```json
{"ok":true,"data":{"agent":"0.4.0","modx":"2.8.8-pl","php":"7.4.33","time":"2026-12-01T16:40:00+03:00","write":false,"file_write":false}}
```

Без ключа или с неверным ключом — `401`. Пока `modx_agent.api_key` не задан, агент закрыт.

## Включение записи

Ресурсы и чанки:

1. Создать в MODX отдельного пользователя с доступом в админку и правами на создание и сохранение
   ресурсов и чанков. Администратора с полными правами лучше не использовать.
2. Создать системную настройку `modx_agent.user` с логином этого пользователя.
3. Создать системную настройку `modx_agent.allow_write` типа «Да/Нет» и включить её.

Файлы, дополнительно:

4. Создать системную настройку `modx_agent.allow_file_write` типа «Да/Нет» и включить её.

Без `modx_agent.allow_write` любая запись отвечает `403 WRITE_DISABLED`.
Без `modx_agent.allow_file_write` запись файлов отвечает `403 FILE_WRITE_DISABLED`.

Включайте запись файлов только там, где она нужна: тот, у кого есть ключ агента, сможет изменить PHP-файл
и выполнить на сайте любой код. На таких сайтах стоит задать `modx_agent.allowed_ips`.

## Запросы

Адрес один: `https://site.ru/modx-agent/`. Ключ — в заголовке `Authorization: Bearer ...`.
Действие и параметры — в адресе (`?action=get_chunk&name=header`) или в JSON-теле запроса.
Запись принимается только запросом POST.

| Действие | Параметры | Что делает |
|---|---|---|
| `ping` | — | Версии агента, MODX и PHP, время сервера, включена ли запись |
| `list_resources` | `parent`, `template`, `context`, `query`, `include_deleted`, `limit`, `offset` | Ресурсы без содержимого. По 50, не больше 200 |
| `get_resource` | `id` | Все поля ресурса, содержимое и значения TV |
| `create_resource` | `fields` | Создаёт ресурс. Нужен `pagetitle`. По умолчанию не опубликован |
| `update_resource` | `id`, `fields` | Меняет переданные поля ресурса |
| `list_chunks` | `query`, `category`, `limit`, `offset` | Чанки без содержимого. По 100, не больше 500 |
| `get_chunk` | `id` или `name` | Чанк с содержимым |
| `create_chunk` | `fields` | Создаёт чанк. Нужен `name` |
| `update_chunk` | `id` или `name`, `fields` | Меняет переданные поля чанка |
| `list_templates` | `query`, `category`, `limit`, `offset` | Шаблоны без содержимого |
| `get_template` | `id` или `name` | Шаблон с содержимым и id привязанных TV |
| `list_tvs` | `query`, `category`, `limit`, `offset` | TV без настроек |
| `get_tv` | `id` или `name` | TV со всеми настройками и id шаблонов |
| `list_files` | `path` | Содержимое одной папки, не больше 500 записей |
| `get_file` | `path` | Текст файла и его `hash` |
| `update_file` | `path`, `content`, `expected_hash`, `clear_cache` | Заменяет содержимое существующего файла |

Ошибки: `{"ok":false,"error":{"code":"...","message":"..."}}`.

## Запись ресурсов и чанков

Поля ресурса в `fields`: `pagetitle`, `longtitle`, `description`, `introtext`, `menutitle`, `alias`, `content`,
`published`, `hidemenu`, `template`, `parent`, `menuindex`.

Поля чанка в `fields`: `name`, `content`, `description`, `category`.

Пример:

```bash
curl -X POST -H "Authorization: Bearer КЛЮЧ" -H "Content-Type: application/json" \
  -d '{"action":"update_chunk","name":"header","fields":{"content":"<header>...</header>"}}' \
  "https://site.ru/modx-agent/"
```

Ответ на изменение содержит прежние значения изменённых полей:

```json
{"ok":true,"data":{"id":12,"changed":["content"],"before":{"content":"..."}}}
```

Как это работает и чего нет:

- Запись идёт через штатные процессоры MODX от имени `modx_agent.user`: проверяются права,
  срабатывают плагины, сбрасывается кеш.
- Копий на сайте агент не хранит. Прежние значения есть только в ответе на запрос.
- Меняются только обычные ресурсы (`modDocument`). Товары и другие типы ресурсов не меняются.
- Значения TV не записываются.
- Удаления нет.
- У статичного чанка MODX записывает содержимое в его файл.
- Шаблоны и TV не записываются.

## Запись файлов

`update_file` целиком заменяет содержимое существующего файла.

```bash
curl -X POST -H "Authorization: Bearer КЛЮЧ" -H "Content-Type: application/json" \
  -d '{"action":"update_file","path":"assets/css/main.css","content":"body{margin:0}","expected_hash":"HASH_ИЗ_GET_FILE"}' \
  "https://site.ru/modx-agent/"
```

Ответ:

```json
{"ok":true,"data":{"path":"assets/css/main.css","size":14,"hash":"...","before":{"size":120,"hash":"...","content":"..."},"cache_cleared":false}}
```

Правила:

- Те же ограничения, что для чтения: только внутри корня сайта, только текстовые типы, не больше 512 КБ, UTF-8.
- Дополнительно закрыты для записи: папка самого агента, `core/model`, `core/xpdo`, `manager`, `connectors`.
- Новые файлы не создаются, файлы не удаляются и не переименовываются.
- `expected_hash` — значение `hash` из `get_file`. Если файл с тех пор изменился, ответ `409 CONFLICT`,
  файл не трогается. Параметр необязательный, но без него можно затереть чужую правку.
- `clear_cache: true` сбрасывает кеш MODX после записи. Нужно, когда меняется файл шаблона или чанка.
- Копий на сайте агент не хранит. Прежнее содержимое есть только в `before` в ответе.
- Права MODX на файлы не проверяются: файл пишет сам PHP, если у него есть права на диске.

## Ограничения чтения

Файлы:

- Только внутри корня сайта. Пути задаются от корня: `assets/css/main.css`.
- Закрыты скрытые файлы и папки (`.git`, `.env`, `.htaccess`), `config.core.php`, `config.inc.php`,
  папки `core/config`, `core/cache`, `core/packages`.
- Читаются только текстовые типы: php, tpl, html, htm, css, scss, less, js, ts, vue, json, xml, svg, txt, md, yml, yaml.
- Не больше 512 КБ, только UTF-8.
- Если папка `core` вынесена за корень сайта, файлы в ней недоступны.

Ресурсы и элементы:

- Чтение идёт от имени анонимного посетителя контекста `web`. Ресурсы из закрытых групп ресурсов
  и элементы из закрытых категорий могут не отдаваться.
- Значения TV отдаются как в базе, без обработки вывода.

## Защита папки

Apache: `.htaccess` в папке закрывает всё, кроме `index.php`. Нужен `mod_rewrite`.

nginx: `.htaccess` не действует. В конфигурацию сайта перед блоком обработки PHP добавить:

```nginx
location ~ ^/modx-agent/(?!index\.php$|$) {
    deny all;
}
```

Проверка: `https://site.ru/modx-agent/src/Agent.php` должен отдавать `403`.

## Особенности

- Сессию MODX агент не создаёт.
- Закрытый сайт (`site_status` = Нет) агенту не мешает: запрос не проходит через обработчик страниц.
- PHP 7.1 и новее.
