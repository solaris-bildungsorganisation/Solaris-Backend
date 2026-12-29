<?php

namespace Database\Seeders;

use App\Models\Faq;
use Illuminate\Database\Seeder;

class FaqSeeder extends Seeder
{
    public function run(): void
    {
        // [category, [question ar, en, de], [answer ar, en, de]]
        $faqs = [
            ['account',
                ['كيف أنشئ حساباً؟', 'How do I create an account?', 'Wie erstelle ich ein Konto?'],
                ['من صفحة التسجيل.', 'From the registration page.', 'Über die Registrierungsseite.']],
            ['account',
                ['نسيت كلمة المرور، ماذا أفعل؟', 'I forgot my password. What should I do?', 'Ich habe mein Passwort vergessen. Was nun?'],
                ['استخدم خيار استعادة كلمة المرور.', 'Use the password reset option.', 'Nutze die Funktion zum Zurücksetzen.']],
            ['courses',
                ['كيف أسجّل في دورة؟', 'How do I enroll in a course?', 'Wie melde ich mich für einen Kurs an?'],
                ['افتح صفحة الدورة واضغط تسجيل.', 'Open the course page and click enroll.', 'Öffne die Kursseite und klicke auf Anmelden.']],
            ['courses',
                ['هل أحصل على شهادة؟', 'Will I get a certificate?', 'Bekomme ich ein Zertifikat?'],
                ['يعتمد ذلك على الدورة.', 'It depends on the course.', 'Das hängt vom Kurs ab.']],
            ['technical',
                ['الفيديو لا يعمل، ماذا أفعل؟', 'The video is not playing. What should I do?', 'Das Video läuft nicht. Was nun?'],
                ['تحقق من الاتصال وحدّث الصفحة.', 'Check your connection and refresh the page.', 'Prüfe die Verbindung und lade die Seite neu.']],
            ['other',
                ['كيف أتواصل مع الدعم؟', 'How can I contact support?', 'Wie erreiche ich den Support?'],
                ['من صفحة تواصل معنا.', 'Through the contact page.', 'Über die Kontaktseite.']],
        ];

        foreach ($faqs as $i => [$category, $q, $a]) {
            Faq::updateOrCreate(
                ['position' => $i + 1],
                [
                    'question' => ['ar' => $q[0], 'en' => $q[1], 'de' => $q[2]],
                    'answer' => ['ar' => $a[0], 'en' => $a[1], 'de' => $a[2]],
                    'category' => $category,
                    'is_published' => true,
                ]
            );
        }
    }
}
