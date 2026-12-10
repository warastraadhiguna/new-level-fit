# Solution X606-S and employee shifts

The X606-S verifies the employee on the device and sends attendance logs to Master
through ADMS. Master keeps the existing employees, shifts, leaves and attendance
report. The old kiosk and Python face service are not required for this flow.
Enable **Absensi Pegawai** in the branch settings for Staff Attendance in Master.

## Local setup

Run the following from the Master folder using the PHP executable for this project.
The migration only adds tables to the existing attendance database.

```powershell
php artisan migrate --path=database/migrations/2026_12_07_000001_create_adms_attendance_tables.php --force
php artisan attendance:adms register ZTC8263500065 --ip=192.168.100.201 --branch=3
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\serve-adms-local.ps1 -Bind 192.168.100.2 -DeviceIps 192.168.100.201
```

The registered device above is Candisari. Use `-Php` with the full Wamp PHP
executable if the default PHP does not support this checkout. The launcher starts
the LAN receiver at port 8081 and a loopback-only Master at port 8082. Keep both
processes running. Restart the launcher after a reboot. The bridge keeps a token
in its process environment and forwards only requests from configured device IPs.
The launcher imports mapped punches every 30 seconds.

On the device, use ADMS, server IP 192.168.100.2, port 8081, domain name off, and
proxy off. Set the device clock to WIB. Choose **Masuk** for state 0 and **Pulang**
for state 1. Other states are retained for review without entering the report.
The registered IP/serial and the device clock matter for matching and activation.

```powershell
php artisan attendance:adms status
php artisan attendance:adms import
```

Use the **ID mesin** displayed in Staff > Attendance > Employees as the device
User ID. This is the numeric employee ID, independent of the employee code.
Leading zeroes are accepted. Use the same numeric ID in every branch where
that employee is allowed to attend. Master automatically imports punches for
active employees in the device branch or employees with all-branch access.
Conflicts with historical mappings are held for review. Logs from before
device registration are retained as `before_activation` and excluded from the report.
View the received logs in Master under **Staff > Attendance > Log Mesin ADMS**.
This is a read-only view for the active branch and uses Attendance Report access.
A checkout received before the matching check-in stays in `missing_check_in`
and is retried. The receiver persists attendance metadata, with no employee
photo, fingerprint or face template. The report uses the existing shift rules,
including overnight checkouts.

## Windows bridge to VPS

On the VPS, deploy this Master code and apply the ADMS migration. Register each
device with its serial, the IP seen by its branch PC, and the branch ID.
Set a distinct random token per device in the VPS Laravel environment:

```dotenv
ADMS_DEVICE_TOKENS='{"ZTC8263500065":"replace-with-a-unique-random-token-at-least-32-characters"}'
```

Refresh Laravel config after setting the tokens. Use the existing Laravel
scheduler to run the importer every minute. Serve `/iclock/cdata`,
`/iclock/getrequest`, and `/iclock/ping` on the Master HTTPS origin with a
trusted certificate. These routes check the token against the serial and verify
the registered source IP from the bridge. Keep MySQL private.

On the branch PC, install Node.js and extract the Windows bridge package to a
local folder. Double-click `Pasang-ADMS.cmd` as the Windows user who runs the
cashier PC. It asks for the Master HTTPS origin, the branch configuration, and
that device's token. It saves the token using Windows user encryption, starts
the bridge, and registers it to run at every login for that Windows user.
Keep the user logged in. If Windows Firewall blocks incoming traffic, allow
inbound TCP on the configured listener port, scoped to the device's LAN IP.

For an existing Candisari installation that opens a terminal, run
`Sembunyikan-ADMS.cmd` from the updated package as the same Windows user.
It updates the task action and restarts the bridge using the saved settings.

The bridge forwards through HTTPS in VPS mode and acknowledges attendance uploads
after Master returns OK. Other POST tables are discarded at the branch. The
bridge reports an error to the device if Master is unavailable. There is no
separate offline queue on the PC. Use `adms.log` in the installed folder and
`php artisan attendance:adms status` on the VPS to check traffic.

## Windows bridge to a separate LAN server

Use the same Windows installer. For Candisari, the Master address is
`http://192.168.100.39:8000`, the bridge listens on PC `192.168.100.2:8081`,
and the X606-S keeps sending to that PC from `192.168.100.201`. Set the device
token on Master and enter the same token on the PC. Only private IPv4 addresses
are accepted for HTTP. Keep HTTP on a trusted LAN and use a separate HTTPS
configuration for the VPS.

## Additional branches

Register each unit by its serial, its own LAN IP, and the branch ID in Master.
Use a bridge per device in VPS mode. If two devices share one PC, give each
bridge a different port and configure its machine accordingly. Use one central
attendance database. Keep device HTTP on the local network.
