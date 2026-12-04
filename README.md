<h1 align="center">Vehicle Maintenance Service Tracking System</h1>

<p align="justify">
A full-stack, production-ready native PHP and MySQL/MariaDB web application connecting Shop / Vehicle Owners, Customers, and System Administrators in one centralized platform to manage fleets, record service histories, schedule advance service bookings, track real-time repair progress, process Philippine Peso (₱) customer transactions, and receive instant WebSocket and email notifications.
</p>

## Features

<div align="justify">
<ul>
  <li><strong>Authentication, RBAC &amp; Security:</strong> Strict role-based access control separating System Administrators, Shop / Vehicle Owners, and Customers, paired with bcrypt password hashing, OWASP rotating Remember Me persistent login with device revocation, Mailpit-ready Forgot Password recovery, failed-login throttling, and server-side defenses against Session Fixation, CSRF, XSS, and IDOR.</li>
  <li><strong>Advance Service Booking &amp; Live Progress Tracking:</strong> Dedicated Customer portal to book appointments in advance, quick-fill previously booked vehicles, reschedule or message the shop, and follow a real-time 7-stage visual progress tracker (Pending through Completed) with live timeline updates and linked payment receipts.</li>
  <li><strong>Customer Transactions &amp; Payment Ledger:</strong> End-to-end shop billing in Philippine Peso (₱) supporting one-click invoice generation from customer bookings, multi-installment payment recording (Cash, GCash, Maya, Bank Transfer, Card), automated status resolution, receivables tracking, and printable receipts.</li>
  <li><strong>Role-Specific Dashboards &amp; Admin Oversight:</strong> Tailored real-time dashboards for Admins, Shop Owners, and Customers featuring fleet KPIs, active shop jobs, collected revenue, system-wide booking oversight with shop reassignment, user role/status management, and audit logs.</li>
  <li><strong>Vehicle &amp; Service Record Management:</strong> Owner-scoped garage and service ledger with normalized license plates, VINs, odometer history logs, registration tracking, replaced parts, service provider defaults, and next-service projections.</li>
  <li><strong>Smart Maintenance Tracking:</strong> Automated calculation engine that classifies scheduled maintenance as Upcoming, Due, or Overdue using both calendar dates and odometer mileage thresholds.</li>
  <li><strong>Real-Time WebSockets &amp; Mailpit Email Delivery:</strong> HMAC-signed native RFC 6455 WebSocket server powering floating toast alerts, in-place progress tracker updates, safe soft dashboard auto-reload, and HTTP fallback sync—paired with Mailpit SMTP integration for password resets, booking confirmations, service milestones, and payment receipts.</li>
  <li><strong>Reporting, Analytics &amp; Modern Responsive UI:</strong> Monthly and yearly cost analytics in ₱, interactive Chart.js visualizations, formula-safe CSV exports, Light and Dark theme switching, collapsible sidebar and settings navigation, and accessible Bootstrap 5 layouts across desktop and mobile devices.</li>
</ul>
</div>
