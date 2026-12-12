# Studio Booking Bot — Laravel demo

A Telegram booking bot for a small studio: clients book, reschedule and cancel in the chat, and the owner runs the schedule from a Laravel admin panel.

![Alex tries the time Anna has just booked: the bot declines and offers the nearest free time](docs/images/simulator.png)

![One day of the studio's schedule in the admin panel](docs/images/schedule.png)

> **This is a demo, not a client project.** The studio, its specialists and its clients are made up.
> The demo runs on a built-in Telegram simulator. The client for the real Telegram Bot API is written
> against the official documentation and covered by tests with stubbed responses; this demo has not
> been run against live Telegram.

## How it works

A small hair and nail studio with three specialists. Clients book in Telegram; the studio sees everyone's day on one schedule.

1. The client opens the bot and taps **Book**, then the service, the specialist (or **Any specialist**), the day, the time and **Confirm**. That is six taps, in one message that changes as they go.
2. The bot offers only times that really fit: the service and the cleanup time after it must end before the break and before the end of the day, and must not touch time off or other bookings.
3. The studio's own Telegram chat gets a message about every booking, change and cancellation a client makes.
4. The bot reminds the client a day before the visit, with **I'll be there** and **Cancel** buttons, and again two hours before.
5. With **My bookings** or `/bookings`, the client moves or cancels a booking, up to 3 hours before it starts. After that, the bot asks them to contact the studio.
6. In the admin panel, the studio books clients who call, moves and cancels bookings, and closes days. The bot tells the client what changed.

Bot commands: `/start`, `/bookings`, `/help`.

## Try it yourself

You need Docker with Compose. No Telegram account or bot token is needed: the demo runs in fake mode.
The first build takes a few minutes: Docker downloads PHP and MySQL and installs the dependencies.

```bash
git clone https://github.com/MaximusBaton/laravel-telegram-booking-demo.git
cd laravel-telegram-booking-demo
cp .env.example .env
docker compose build
docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
docker compose run --rm app php artisan migrate --seed
docker compose up -d
```

On Linux, if your user ID is not 1000, add `UID=` and `GID=` lines with the output of `id -u` and `id -g` to `.env` before `docker compose build`.

Open http://localhost:8000. It has two links:

- **Simulator** — no login. On the left, a chat with the bot as Anna, Alex or Maria; on the right, the studio's chat.
- **Admin panel** — log in as `admin@example.com` with the password `password`.

In the simulator, follow the **Try this** steps at the top:

1. As Anna, tap **Book** in the chat and book any time. The studio's chat gets a message.
2. Switch to Alex and tap **Try Anna's time**: the bot says it is taken and offers the nearest free time.
3. Back as Anna, tap **Send reminder now** next to her booking, then **I'll be there** in the reminder.
4. Send `/bookings` and move the booking to another time. Watch the studio's chat.
5. Cancel the booking from `/bookings`. The time is free again for Alex.

After each step, open **Schedule** in the admin panel to see the booking appear, move and go. **Reset simulation** puts Anna, Alex, Maria and the studio's chat back to the start; the rest of the demo data stays.

> **Not for a public server.** Fake mode, the simulator and the demo data are for trying the demo on your
> own machine: anyone can open the simulator, and the admin password is published in this README. The ports
> are bound to 127.0.0.1 only. For a real bot, see [Going live](#going-live).

## What it handles

These are the places where simple booking bots usually break. Each one has tests.

- **Two clients confirm the same time at the same moment.** One of them gets it; the other is offered the nearest free time straight away. — [ConcurrencyTest](tests/Feature/Booking/ConcurrencyTest.php), [BookingsTest](tests/Feature/Booking/BookingsTest.php)
- **A client taps a time in an old message, and that time is gone.** A polite answer and a fresh list instead of an error. Tapping **Confirm** twice makes one booking. — [BookingInTheBotTest](tests/Feature/Bot/BookingInTheBotTest.php)
- **The service does not fit before the lunch break or the end of the day.** Such times are not offered; the cleanup time after the service counts too. — [AvailabilityTest](tests/Feature/Booking/AvailabilityTest.php)
- **The clocks change.** Working hours stay in the studio's local time. On the night the clocks go forward, 02:30 is never offered; the hour that repeats in autumn cannot be booked twice. — [AvailabilityTest](tests/Feature/Booking/AvailabilityTest.php), [BookingsTest](tests/Feature/Booking/BookingsTest.php)
- **A booking is moved or cancelled after its reminder was planned.** The old reminder never goes out, and the new time gets its own. A client who books for tomorrow afternoon gets no late "day before" reminder. — [RemindersTest](tests/Feature/Booking/RemindersTest.php)
- **The studio closes a day that already has bookings.** Before saving, the admin panel lists them: cancel them and let the bot tell the clients, or keep them and sort them out. Nothing disappears silently. — [TimeOffAdminTest](tests/Feature/Admin/TimeOffAdminTest.php)
- **A specialist's hours change, or they stop working.** New bookings follow the new hours; existing ones stay and are listed under **Needs attention**. — [ServicesAndSpecialistsTest](tests/Feature/Admin/ServicesAndSpecialistsTest.php)
- **A client blocked the bot.** The reminder is marked as not delivered, and the booking is listed under **Needs attention** with the client's phone number, if the studio has it. — [RemindersTest](tests/Feature/Booking/RemindersTest.php), [SendTelegramMessageTest](tests/Feature/Telegram/SendTelegramMessageTest.php)

Also covered: forged button data, cancelling too close to the visit, the studio booking a taken time from the admin panel, HTML in names, fake webhook requests, Telegram sending the same update twice, rate limits (429) and Telegram being down after a booking is made.

## Admin panel

![Add time off: the bookings in that time are listed before saving](docs/images/time-off.png)

- **Schedule** — the home page: one column per specialist, breaks and days off shaded, a line for the current time. Click a free time to book it, or a booking to open it. Bookings that need the studio's attention are listed on top.
- **Bookings** — search and filters. Book a client who calls; move, cancel, mark as completed or no-show. The bot tells the client; if it cannot reach them, the panel says so and shows their phone number.
- **Clients** — clients from the bot and clients added by phone. Only the studio enters a phone number; the bot never asks for it. **Delete personal data** removes the name, phone number and Telegram account and cancels upcoming bookings.
- **Services**, **Specialists** with working hours and breaks, **Time off** for one specialist or the whole studio.
- **Event log** — everything that happened and who did it.
- **Studio settings** — name, address, time zone, booking rules and the studio's Telegram chat.

Times in the panel are in the studio's time zone and say so. The event log is in UTC.

## Adapting it

Changed in the admin panel, without code:

- services: length, cleanup time after them, price, who does them;
- specialists, their working hours and breaks, and time off;
- booking rules: how long in advance and how far ahead clients can book, whether the bot offers times every 15, 30 or 60 minutes, how many upcoming bookings a client can have, and until when they can move or cancel;
- the studio's name, address, time zone, currency and Telegram chat.

Needs development: online payment or deposits, several locations, syncing with Google Calendar, another language for the bot (its texts are in English), reminders by SMS or email.

## Going live

1. Create a bot with [@BotFather](https://t.me/BotFather).
2. Set the environment in `.env`:

   | Variable | Value |
   |---|---|
   | `TELEGRAM_DRIVER` | `bot` |
   | `TELEGRAM_BOT_TOKEN` | the token from BotFather |
   | `TELEGRAM_BOT_USERNAME` | the bot's username, without `@` |
   | `TELEGRAM_WEBHOOK_SECRET` | optional: 1–256 characters `A-Z a-z 0-9 _ -`; if empty, it is derived from `APP_KEY` |
   | `APP_URL` | your public `https://` address |
   | `APP_ENV`, `APP_DEBUG` | `production`, `false` |

3. Run the migrations **without** `--seed`: the demo seeder refuses to run in `bot` mode. Create an admin. The command asks for a password:

   ```bash
   php artisan migrate
   php artisan admin:create you@example.com
   ```

4. In the admin panel, fill in **Studio settings**, then **Services** and **Specialists** with their working hours.
5. For messages to the studio, add the bot to the studio's Telegram group and enter the group's chat ID in **Studio settings**.
6. Choose how the bot receives updates. Both use the same handler.
   - **Webhook** (needs HTTPS): `php artisan telegram:webhook set` registers `APP_URL/api/telegram/webhook` with the secret and the update types the bot needs.
   - **Long polling** (no public port needed): `docker compose --profile telegram up -d poll`.
7. Keep the queue worker and the scheduler running (the `queue` and `scheduler` services in `docker-compose.yml`): reminders and all messages go through them.

`docker-compose.yml` is made for development (`php artisan serve`). On a server, put the app behind a regular web server.

## Tests and checks

```bash
docker compose run --rm app php artisan test
docker compose run --rm app vendor/bin/phpstan analyse --memory-limit=1G
docker compose run --rm app vendor/bin/pint --test
docker compose run --rm app composer audit
```

The tests run on MySQL 8.4 in Docker, with network access forbidden. For two clients booking at the same moment, a second database connection plays the other client. The Telegram client is tested on responses in the format from the Bot API documentation, including errors 400, 403, 429 and 5xx. GitHub Actions runs the same four checks on every push.

## Stack

Laravel 13, PHP 8.6, MySQL 8.4, Filament 5, database queue, Docker Compose. The Telegram client is a small class on Laravel's HTTP client, without third-party SDKs.
