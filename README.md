# LINE Bot Render (LINE OA Sales & PromptPay Bot)

ระบบ LINE Bot สำหรับช่วยขายสินค้าบน **LINE Official Account (LINE OA)** พัฒนาด้วยภาษา PHP เชื่อมต่อผ่าน LINE Messaging API พร้อมระบบแสดงแคตตาล็อกสินค้าและสร้าง QR Code ชำระเงินผ่าน PromptPay อัตโนมัติ

*(A PHP-based LINE Bot built with the LINE Messaging API for LINE Official Accounts, featuring automated product catalog responses, webhook handling, and PromptPay QR payment generation for small online shops.)*

---

## ✨ ฟีเจอร์หลัก (Features)

- **LINE Messaging API Webhook (`webhook.php`)**: จัดการข้อความและตอบกลับลูกค้าอัตโนมัติ
- **PromptPay QR Payment (`promptpay_lib.php`, `promptpay_qr.php`)**: สร้าง QR Code สำหรับรับชำระเงินผ่านพร้อมเพย์
- **Docker Ready (`Dockerfile`)**: พร้อมนำไป Deploy บนแพลตฟอร์มอย่าง Render หรือ Vercel ได้ทันที

---

## 🚀 การนำไปใช้งาน (Getting Started)

1. Clone โปรเจกต์นี้:
   ```bash
   git clone https://github.com/KhayThuk/linebot-render.git
   ```
2. ตั้งค่า **Environment Variables** ในเซิร์ฟเวอร์ของคุณ (ห้ามใส่ข้อมูลลับลงในโค้ดโดยตรง):
   - `LINE_CHANNEL_ACCESS_TOKEN`
   - `LINE_CHANNEL_SECRET`
   - ข้อมูลเบอร์โทรหรือเลขประจำตัวผู้เสียภาษีสำหรับ PromptPay
3. นำ URL ของ `webhook.php` ไปตั้งค่าใน **LINE Developers Console**

---

## 🛠️ แผนการพัฒนาต่อ (Roadmap)

- [ ] แยกไฟล์ตั้งค่าสินค้าให้แก้ไขได้ง่ายขึ้น
- [ ] เพิ่มคู่มือการติดตั้งแบบละเอียดสำหรับร้านค้าออนไลน์รายย่อย
- [ ] ปรับปรุงโครงสร้างโค้ดและเพิ่มความปลอดภัยให้กับระบบ Webhook

---

## 📄 สัญญาอนุญาต (License)

โปรเจกต์นี้เผยแพร่ภายใต้สัญญาอนุญาต [MIT License](LICENSE)
