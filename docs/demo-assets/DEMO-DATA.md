# Demo data on the live server (added 2026-11-23)

Added so Google Play reviewers see a working app. **Remove the five demo salons before real launch.**
Their ids are also on the server in `/root/demo-salons.json`.

## Demo salons — owner: admin 9168281183 (Pimpri Chinchwad)
All on the Commission Model at 10%, advance payment off (customers pay at the salon).

| Salon | Locality | Services | Staff (fake numbers, not real mobiles) |
|---|---|---|---|
| Glow Studio (`a349df7e-eeed-49a8-b345-4354cb09dfa2`) | Wakad | 10 | Neha Kulkarni 1000000001, Rohit Pawar 1000000002 |
| The Men's Lounge (`a349df7f-e2fd-428b-81fa-c4b9d93f3451`) | Chinchwad | 7 | Imran Shaikh 1000000003 |
| Blush & Bloom (`a349df80-905c-4d8b-91ff-39a7ca2f80b1`) | Akurdi | 11 | Pooja Jadhav 1000000004, Sneha Patil 1000000005 |
| Urban Trim (`a349df81-78e3-4bd8-90e0-14e814e933d5`) | Pimpri | 4 | Akash More 1000000006 |
| Serenity Spa & Salon (`a349df82-0486-4f4f-94ff-a95497c332fe`) | Ravet | 8 | Kavya Iyer 1000000007, Sameer Deshmukh 1000000008 |

Approving each salon also put 2,350 welcome coins in its wallet.

## Not demo — keep
- **Apple Salon** (Nigdi) — your own salon: 18 services, open 10:00–21:00, owner is the stylist.
- **Banners** (SuperAdmin → Banners): "Book in seconds", "Skip the wait" (all cities), "Now in Pimpri Chinchwad" (that city only). Generic BookALook promos, no offers; fine to keep after launch. Images: `banner-*.png` in this folder.

## Google review login
Customer app: 9404977161 with the fixed code in `backend/storage/app/play-review-login.txt`.
