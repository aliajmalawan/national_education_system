# Live par lagana: GitHub se cPanel (Git Version Control)

Site: https://nationaleducationsystem.com  |  Repo: github.com/aliajmalawan/national_education_system  |  Branch: `main`

## Pehli dafa (sirf ek baar)
1. **cPanel > MySQL Databases:** database + user banayen, user ko database par *ALL PRIVILEGES* dein.
2. **cPanel > phpMyAdmin:** us database mein `nes-database.sql` import karein.
   (SQL file GitHub par nahi hoti, usay computer se seedha upload karein. Import ke baad file delete kar dein.)
3. **cPanel > Git Version Control > Create:** Clone URL `https://github.com/aliajmalawan/national_education_system.git`,
   Repository Path jaise `/home/CPANELUSER/repositories/nes` (public_html **nahi**), Branch `main`.
   (Private repo ho to cPanel ki SSH key GitHub mein *Deploy key* ke taur par lagani hogi.)
4. **Manage > Pull or Deploy > Deploy HEAD Commit.** `.cpanel.yml` files ko `public_html` mein copy karta hai.
5. **File Manager > public_html/includes/:** `config.local.example.php` ki copy banayen, naam `config.local.php`,
   us mein cPanel wala database name, user aur password likhen. (Yeh file sirf server par rehti hai, GitHub par nahi jaati.)
6. https://nationaleducationsystem.com kholen. **/AdminCP/** mein admin login karke *My Account* se password badlein.
7. Jab https par padlock aa jaye: `.htaccess` mein "LIVE SITE ONLY" wali lines ke shuru se `#` hata dein.

## Har update par
Computer par: `git add -A` > `git commit -m "..."` > `git push`
cPanel par: Git Version Control > Manage > **Update from Remote**, phir **Deploy HEAD Commit**.

## Agar "We will be right back" aaye
Website database tak nahi pahunch rahi. File Manager mein `public_html/includes/` ke andar ek **khali file `debug.on`** banayen
(New File), page refresh karein: sabab likha aa jayega (PHP version, config.local.php mojood hai ya nahi, database name/user,
password ki lambai, aur MySQL ka error). Theek karne ke baad `debug.on` delete kar dein.
Aam wajoohat: `config.local.php` na banna, database/user ka naam cPanel prefix ke bina, user ko database par privileges na milna,
password mein `'` ya `\`.

## Yaad rakhein
- `includes/config.local.php`, `includes/debug.on` aur `*.sql` kabhi GitHub par na daalen (`.gitignore` mein hain).
- Admin panel se live par upload ki gayi tasveerein `public_html/uploads` mein rehti hain; deploy unhein delete nahi karta.
- Live par admin se kiya hua content (database) GitHub se nahi aata, sirf code aur local `uploads`/`images` aate hain.
