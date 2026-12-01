<div align="center">
<img width="1200" height="475" alt="GHBanner" src="https://ai.google.dev/static/site-assets/images/share-ais-513315318.png" />
</div>

# InternSpace

InternSpace is a Vite/React application with a PHP API using MySQLi and MySQL persistence.

## Run locally

**Prerequisites:** Node.js, PHP 8.1+ with the `mysqli`, `curl`, `fileinfo`, and `mbstring` extensions, and MySQL.

1. Install dependencies with `npm install`.
2. Create a MySQL database and user, then copy `.env.example` to `.env` and set `MYSQL_HOST`, `MYSQL_PORT`, `MYSQL_USER`, `MYSQL_PASSWORD`, and `MYSQL_DATABASE`. Keep `FRONTEND_ORIGIN` at `http://localhost:3000` for the default Vite URL. In development, the API also permits `http://localhost:3001` because Vite uses that port when 3000 is already occupied; production only permits the configured origin.
3. Configure SMTP in `.env` to send verification and password-reset emails. Keep these values private and restart the API after changing `.env`.
4. Start the PHP API and frontend together with `npm run dev`. It applies database migrations automatically before starting the servers. Vite proxies `/api` requests to the local PHP API.
5. To provision the first administrator, set `ADMIN_BOOTSTRAP_EMAIL`, `ADMIN_BOOTSTRAP_NAME`, and `ADMIN_BOOTSTRAP_PASSWORD`, then run `npm run seed:admin`. The command does not create an administrator unless those values are set.

Uploads are limited to 5 MB and stored in `.private_uploads` outside the public web root. Do not expose or commit that directory. Student and company premium subscriptions both use Midtrans Snap.

## PHP API data operations

The PHP API persists student profiles and applications, company profiles and projects, and admin reviews in MySQL. Students can withdraw only submitted applications (`DELETE /api/v1/applications/{id}`); companies can delete their own projects only when they have no applications (`DELETE /api/v1/projects/{id}`). Profile, project, application, and admin operations are authenticated and role-scoped. MySQL unique constraints prevent duplicate account emails, student NIMs, normalized skills, and applications for the same project/student; writes report conflicts when a concurrent request hits one of those constraints.

Student registration and administrator invitations create the student profile in the same transaction as the account. Migration `003_student_profiles_backfill.sql` creates editable placeholder profiles for older student accounts that lack one; students can manage their details and resume from `/student/profile`.

## Midtrans

Set `MIDTRANS_SERVER_KEY`, `MIDTRANS_CLIENT_KEY`, and `MIDTRANS_IS_PRODUCTION` in `.env`. Use both keys from the same Midtrans environment: sandbox keys with `MIDTRANS_IS_PRODUCTION=false`, or production keys with `MIDTRANS_IS_PRODUCTION=true`. The API validates the key type before creating a transaction and sets the per-transaction finish URL to `APP_URL/payment/success` (`http://localhost:3000/payment/success` by default). After checkout, the app verifies the transaction directly with Midtrans and also accepts signed notifications; either path activates premium only after server-side confirmation. Keep the server key private; if it appears in logs or is shared, rotate it in the Midtrans dashboard. For local webhook testing, expose the API port with ngrok and set Midtrans **Payment Notification URL** to `https://<ngrok>/api/v1/payments/midtrans/notification`. Update `<ngrok>` whenever ngrok gives you a different public URL. The notification endpoint verifies Midtrans signatures before activating premium.

## Verification

Run `npm run build` to validate the frontend. The legacy Express backend scripts (`dev:api`, `start:api`, `migrate`, `seed:admin`, `typecheck:api`, and `test:api`) remain available but are not used by the PHP API.
