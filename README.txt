=====================================================================
               HJ NETWORK — ISP BILLING SYSTEM  (v9)
=====================================================================
Internet (ISP) customers ka billing, renew, payment aur WhatsApp
reminder system. PHP + MySQL — cPanel / koi bhi hosting, ya Laragon (PC).

---------------------------------------------------------------------
 FEATURES
---------------------------------------------------------------------
 - Customers: naam, User ID, Area, 3 phone numbers tak, CNIC, address,
   package, expiry date + time
 - Renew: ek click, nayi expiry agle mahine 11:59 AM (Settings se badlein),
   bill khud banta hai, double click se 2 dafa renew nahi hota
 - Payment: poori ya thori; purane bill mein pehle jama hoti hai,
   zyada ho to advance
 - WhatsApp (billsystem.pk): expiry se pehle reminder + expiry message
   (customer ke SAB numbers par), bill / receipt / slip IMAGE (4 designs)
 - Dealer WhatsApp: har dealer apne portal se alag number link karta hai;
   dealer customers ke messages usi number se jate hain
 - Dealer Invoices mein har dealer ka ek cumulative invoice; repeat update se
   duplicate charges nahi bante, naye package increases date-wise add hote hain
 - Purane dealer invoices history mein rehte hain; cumulative PDF dealer ke
   saved phone number par client admin ke linked WhatsApp se bheji ja sakti hai
 - Areas, search (naam, User ID, phone, area), Monthly report, Excel,
   customer statement, thermal slip print (58 / 80 mm), staff users
 - Client Admin / Dealer password recovery by one-time email code
 - Har delete / renew / payment par "Yes / No" confirm popup

---------------------------------------------------------------------
 A) LIVE SERVER PAR INSTALL (cPanel / StackCP / koi bhi hosting)
---------------------------------------------------------------------
 Zaroorat: PHP 8.0+ (8.1-8.3 behtar), MySQL 5.7+ / MariaDB 10.3+,
            PHP extensions: pdo_mysql, gd, curl, mbstring, openssl (aam tor par on hoti hain)

 1. Hosting panel mein MySQL database + user banayein, user ko database
    par ALL PRIVILEGES dein. Naam aur password note kar lein.
 2. File Manager mein public_html (ya domain ka folder) kholein, ye zip
    upload karke Extract karein. "isp_billing" folder ban jayega. `vendor/`
    folder bhi upload karein (email OTP ke liye PHPMailer is mein hai).
 3. isp_billing/config.php Edit karein:
        'db_name' => 'aap_ka_database',
        'db_user' => 'aap_ka_user',
        'db_pass' => 'aap_ka_password',
 4. Browser mein kholein:  https://aapki-site.com/isp_billing/install.php
    Admin username + password (kam az kam 8 characters) banayein > Install.
 5. Install ho jaye to install.php file DELETE kar dein (zaroori).
 6. Login > Settings mein:
      - Company naam, phone, address, currency
      - WhatsApp: Provider "BillSystem.pk", API Key, Sender number > Save > Test
      - "Public link of this system" (khali ho to khud bhar jata hai)
      - Super Admin > Settings > Email OTP: Gmail account aur naya Google App Password
        save karein, phir "Test email delivery" se pehle test karein.
        App Password chat, screenshots, ya public code mein share na karein.
      - WhatsApp slip design + Preview
      - Expiry time on renew (default 11:59 AM)
    Profile mein recovery email confirm karein. Har dealer ke record mein
    unique recovery email add karein. Packages > apne packages ki qeemat set karein.

 Auto reminders (browser band ho tab bhi):
    Settings > "Cron job link" copy karein, phir
    Panel > Cron Jobs > har 5 minute (*/5 * * * *):
      curl -s "COPY_KIYA_HUA_LINK" >/dev/null
    (System browser mein khula ho to har minute khud bhi check karta hai.)

 SSL: .htaccess ki aakhri 3 lines se # hata dein to http khud https par
      chala jayega.

---------------------------------------------------------------------
 B) PC PAR (LARAGON / XAMPP)
---------------------------------------------------------------------
 1. isp_billing folder ko C:\laragon\www\ mein rakhein.
 2. HeidiSQL / phpMyAdmin mein "isp_billing" naam ka database banayein.
 3. config.php:  db_name => 'isp_billing', db_user => 'root', db_pass => ''
 4. http://localhost/isp_billing/install.php > admin banayein > install.php delete.
 5. Auto reminders: setup_auto_reminders.bat par ek dafa double-click
    (zaroorat ho to Run as administrator).
 6. Baileys WhatsApp use karna ho to Node.js LTS 22.18+ system-wide install
    karein, phir setup_whatsapp_bridge.bat par right-click > Run as administrator.
    Yeh private token khud banata, dependencies install karta, aur Windows
    Task Scheduler mein startup service set karta hai. Token copy/enter nahi
    karna hota. Phir Settings > Baileys > Connect WhatsApp se QR scan karein.
 Note: PC (localhost) se WhatsApp slip IMAGE nahi ja sakti, text slip jati hai.
       Image ke liye system live domain par hona chahiye.

---------------------------------------------------------------------
 WHATSAPP (billsystem.pk)
---------------------------------------------------------------------
 Text : POST https://api.billsystem.pk/public/send-message
        api_key, sender, number, message, footer
 Image: POST https://api.billsystem.pk/public/send-media
        api_key, sender, number, media_type=image, caption, url
 - Reminder + expiry message: customer ke teeno numbers par
 - Bill / receipt / slip: sirf pehle (main) number par
 - Fail ho to har number par 3 dafa koshish

 ---------------------------------------------------------------------
  WHATSAPP (BAILEYS — CLIENT ADMIN + DEALERS)
 ---------------------------------------------------------------------
   - PHP portal aur bridge same host par hon; persistent Node.js 22.18+ process,
     npm, outbound HTTPS aur PHP se 127.0.0.1:3210 access zaroori hai.
   - Windows/XAMPP: Node.js LTS (all users) install karke
     setup_whatsapp_bridge.bat ko ek dafa Administrator ke taur par run karein.
     Scheduled Task bridge ko server startup par chalata aur failure par retry karta.
   - Linux VPS/dedicated server: Node.js 22.18+, npm, systemd install hon.
     Application owner se `PHP_BRIDGE_USER=www-data bash wa-bridge/setup-linux.sh`
     chalayein; `www-data` ko apne PHP-FPM/Apache user se replace karein.
   - Shared hosting par persistent Node.js/systemd available na ho to Baileys
     bridge supported nahi. Hosting provider ka persistent Node app manager use
     karna ya supported WhatsApp API provider select karna zaroori hai. Bridge
     token ko public URL, browser, screenshot ya chat mein kabhi na rakhein.
   - Session database aur token webroot se bahar private `wa-service` folder mein
     rehte hain. Normal server restart par saved SQLite session reconnect hoti hai;
     QR dobara tabhi chahiye jab WhatsApp linked device ko revoke/log out kare.
   - Client Admin: Settings > Connect WhatsApp se QR scan kare.
   - Dealer: apne portal mein My WhatsApp khol kar apna QR scan kare.
   - Dealer ke customers ke reminders, bills aur slips dealer ke linked number
     se jate hain; client-admin ka number fallback ke taur par use nahi hota.

---------------------------------------------------------------------
 BACKUP / UPDATE
---------------------------------------------------------------------
 - Backup: phpMyAdmin > database > Export (SQL). Har hafte ek dafa karein.
 - Update: nayi files upload karke overwrite karein. Database khud upgrade
   ho jata hai (pehli dafa login page kholte hi). config.php overwrite na karein.

---------------------------------------------------------------------
 MASLE (PROBLEMS)
---------------------------------------------------------------------
 - "Could not connect to the database": config.php ka naam/user/password check karein.
 - Slip text mein ja rahi hai: laal message mein wajah likhi hoti hai
   (localhost, GD band, ya API error).
 - Password bhool gaye: login page par "Reset it with an email code" use karein.
   Gmail SMTP ke liye live server se smtp.gmail.com:587 TLS connection allow hona chahiye.

---------------------------------------------------------------------
 HJ Network — ISP Billing System
=====================================================================
