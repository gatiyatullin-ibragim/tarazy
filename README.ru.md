# Tarazy

Онлайн-судья для университетских курсов и контестов по программированию: студент отправляет код, изолированная
песочница на Rust запускает его на скрытых тестах, вердикт приходит в реальном времени.

> **Состояние: фаза 5 из 10.** Студент выбирает одну из двенадцати оригинальных задач (поиск, темы, сложность,
> отметка «решена»), отправляет решение на C++ или Python, и вердикт приходит на страницу сам. Преподаватель пишет
> задачу в браузере — с формулами, тестами, подзадачами, своим чекером и авторскими решениями — и публикует её только
> после проверки пакета на настоящих судьях. `kill -9` любого звена конвейера ничего не теряет (проверяется в CI).
> Контесты — в фазе 6. Начните с [плана](docs/PLAN.md) и [обзора архитектуры](docs/architecture/overview.md).
> Техническая документация написана на английском. English: [README.md](README.md).

## Что здесь интересного
- **Чужой код считается враждебным.** Решения, их компиляция и чекеры преподавателей выполняются в собственной
  песочнице: пространства имён, корень только для чтения, seccomp-списки по языкам, лимиты cgroups v2. Остаточный риск
  общего ядра назван прямо ([ADR-0003](docs/adr/0003-own-sandbox.md), [модель угроз](docs/security/threat-model.md)).
- **Посылки не теряются и не дублируются** по устройству системы: transactional outbox, доставка at-least-once,
  идемпотентные результаты, защита от устаревших попыток ([путь посылки](docs/architecture/submission-flow.md)).
- **Числа можно воспроизвести.** Каждая цифра производительности ссылается на сырые данные и команду.
  Нагрузка пока не измерена (фаза 8).

## Запуск
Нужны Docker с Compose v2, GNU make, bash, openssl. Больше ничего на машину ставить не нужно.
```sh
git clone https://github.com/gatiyatullin-ibragim/tarazy && cd tarazy
make up      # создаёт .env со случайными секретами, собирает, мигрирует: http://localhost:8080, почта на :8025
make seed    # по желанию: вымышленные демо-аккаунты (demo-*@example.test), пароль = DEMO_PASSWORD в .env
make test    # Pest: unit, контракты, архитектура, feature (настоящий PostgreSQL); проверка типов и сборка фронтенда
make e2e     # браузерные тесты с axe; нужны `make up` и `make seed`
make chaos   # SIGKILL воркеру, раннеру, consumer и relay посреди проверки; каждая посылка всё равно проверена ровно один раз
make demo-check  # проверка пакетов двенадцати демо-задач на работающих судьях
```
`make up` поднимает судью (`sandbox-runner` в привилегированном контейнере, `judge-worker` без привилегий) рядом с
веб-приложением только для разработки; в production они живут на отдельной машине без доступа к базе.
Первого администратора назначают из консоли: `docker compose run --rm web php artisan tarazy:role you@example.test admin`.

## Проверка машины для песочницы
```sh
make doctor          # ядро, cgroups v2, пространства имён, seccomp
make judge-hostile   # враждебный набор из п. 6.5 брифа против настоящего sandbox-runner (привилегированный контейнер)
make judge-calibrate # разброс времени эталонной программы на этой машине
make judge-shell     # оболочка с запущенным sandbox-runner; например: judge run --lang cpp20-gcc --source a.cpp --tests DIR
```
Песочнице нужен Linux с cgroups v2. На macOS проверка идёт в Lima VM или в привилегированном контейнере Docker,
подробнее в [scripts/doctor/README.md](scripts/doctor/README.md).

## Документация
| | |
|---|---|
| [docs/PLAN.md](docs/PLAN.md) | фазы, риски, решения |
| [docs/architecture/](docs/architecture/) | C4, путь посылки, модель данных, сценарии отказов |
| [docs/adr/](docs/adr/) | архитектурные решения |
| [docs/security/threat-model.md](docs/security/threat-model.md) | модель угроз STRIDE и остаточные риски |
| [docs/security/sandbox.md](docs/security/sandbox.md) | слои песочницы, seccomp, приоритет вердиктов, враждебный набор |
| [docs/performance/measurement.md](docs/performance/measurement.md) | как измеряются время и память, данные калибровки, влияние SMT, турбо и виртуализации |
| [docs/product/problem-format.md](docs/product/problem-format.md) | как написать задачу: условие, чекеры, валидатор, формат пакета (на английском) |
| [contracts/](contracts/) | JSON Schema сообщений PHP↔Rust и пакета задачи, общие примеры для тестов обеих сторон |
| [docs/KNOWN_LIMITATIONS.md](docs/KNOWN_LIMITATIONS.md) | что не сделано или сделано слабо |
| [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md) | как участвовать, как сообщить об уязвимости |

## Лицензия
[Apache-2.0](LICENSE).
