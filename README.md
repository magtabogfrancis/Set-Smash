# Set & Smash

A web-based court rental and open play management system built with **PHP**, **Microsoft SQL Server**, and **Bootstrap**.

## Features

### For Players
- **Court Rental & Slot Booking:** View real-time hourly court availability (`OPEN`, `BOOKED`, `BLOCKED`) by date, venue, or sport, and reserve court slots with automatic receipt generation (`courtrental.php`).
- **Open Play Sessions:** Browse and filter upcoming open play games by sport, skill level, venue, date, or status (`openplays.php`), join or leave sessions, and track reserved slots (`openplaydetails.php`).
- **Player Dashboard & Rankings:** View active reservations, joined open play sessions, receipts (`playerdashboard.php`), and player standings (`rankings.php`).

### For Venue Managers
- **Court & Schedule Management:** Add new court rentals, update court details and hourly rates, toggle active status, and view active bookings (`courtrental.php`, `courtrentaldetails.php`).
- **Open Play Hosting:** Create, edit, cancel, reopen, or remove open play sessions with automatic court schedule conflict detection (`openplays.php`, `openplaydetails.php`).
- **Admin Dashboard:** Centralized management view for venues, courts, bookings, and open play activity (`admindashboard.php`).

## Tech Stack
- **Backend:** PHP (`sqlsrv` extension)
- **Database:** Microsoft SQL Server (`Chuck\SQLEXPRESS`, Database: `DLSU`)
- **Frontend:** HTML5, CSS3 (`style.css`), Bootstrap, Font Awesome, JavaScript (`app.js`)

## Project Structure
- `index.php` — Landing page
- `auth.php`, `login.php`, `register.php`, `logout.php` — Authentication and role-based session access
- `header.php`, `navbar.php`, `footer.php` — Shared layout and navigation components
- `courtrental.php`, `courtrentaldetails.php` — Court rental browsing, transactional booking (`UPDLOCK, HOLDLOCK`), and manager controls
- `openplays.php`, `openplaydetails.php` — Open play listing, filtering, slot joining, and session management
- `playerdashboard.php`, `admindashboard.php` — Role-specific dashboards
- `rankings.php` — Player rankings view

## Database Tables (`DLSU`)
- `dbo.users` — Player and Venue Manager accounts
- `dbo.venues` — Sports venues and operating hours
- `dbo.courts` — Courts, sport types, and hourly rates
- `dbo.courtbookings` — Court rental reservations, receipts, and participant names
- `dbo.blockedslots` — Maintenance or venue schedule blocks
- `dbo.openplaysessions` — Hosted open play sessions and capacity settings
- `dbo.openplayparticipants` — Joined players, reserved slots, receipts, and participant names

## Setup
1. Place the project folder inside your local PHP server root (e.g., XAMPP `htdocs`).
2. Ensure the PHP `sqlsrv` drivers are enabled and SQL Server (`Chuck\SQLEXPRESS`) is running with the `DLSU` database configured.
3. Open `index.php` in your browser.
