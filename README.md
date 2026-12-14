# RIGHTWAY CLUB

RIGHTWAY CLUB-এর ওয়েবসাইট (rightwayclub.com)। একটি স্ট্যাটিক পেজ: `index.html` (লোগো ফাইলের ভেতরেই আছে)।

- পাবলিক সাইট: হোম, সম্পর্কে, মেম্বারশিপ, ইভেন্ট, ডিরেক্টরি, বিজনেস পোস্ট, গ্যালারি, যোগাযোগ (বাংলা/ইংরেজি)
- `#member` ও `#admin`: ডেমো প্যানেল, ডেটা শুধু ব্রাউজারের localStorage-এ থাকে। আসল লগইন ও ডেটাবেস এখনো যুক্ত হয়নি।

ডিপ্লয়: cPanel File Manager-এ `public_html`-এ `index.html` আপলোড।

## আপডেট দেওয়া
cPanel → Git Version Control → rightway-club → Manage → Pull or Deploy → "Update from Remote", তারপর "Deploy HEAD Commit"। `.cpanel.yml` ফাইলটা `index.html` কে `/home/paikarin/rightwayclub.com/` এ কপি করে।
