# Multi-Institute ITI ERP

Bihar private ITI ERP with a PHP/MySQL API and a Vue 3/Vite frontend.

## Start the local PHP API

Run this command from the repository root and keep the terminal open.

```powershell
php -S 127.0.0.1:8080 -t backend/public
```

Open [the health endpoint](http://127.0.0.1:8080/api/health) to verify that the API returns `{"status":"ok"}`. Press `Ctrl+C` in the server terminal to stop it.

## Global master commands

CTS Trade, Shift और Academic Year सभी institutes के लिए साझा हैं। Server operator इन्हें PowerShell से manage करता है। Institute के forms में इन्हें dropdown से चुना जाता है।

### PowerShell में शुरुआत

XAMPP में MySQL चालू रखें। CLI सीधे configured database से जुड़ती है। इसके लिए PHP web server या ERP login की जरूरत नहीं है। Database का नाम `backend/.env` में `DB_NAME` से देखें। अगर PowerShell में पहले से `$env:DB_NAME` सेट है तो उस database का उपयोग होगा।

```powershell
cd C:\xampp\htdocs\myProject\iti-erp
php backend/bin/global-master.php --help
```

नीचे हर पंक्ति एक अलग operation है। पहले `list` से मौजूदा records देखें। `create` चलाने पर नया ID मिलता है, जैसे `Created shift ID 7`। बाकी commands में उदाहरण के ID की जगह उसी table का वास्तविक ID दें। Shift number और database ID अलग हो सकते हैं। उदाहरण के trade codes और dates अपनी entry के अनुसार बदलें।

### CTS Trade · `cts_trades`

| काम | PowerShell command | असर |
|---|---|---|
| सूची देखें | `php backend/bin/global-master.php trade list` | सभी active और inactive trades उनके ID सहित दिखाता है। |
| Trade बनाएँ | `php backend/bin/global-master.php trade create "Demo Trade" DEMO-DGT-01 24 20 DEMO-01` | क्रम से नाम, DGT trade code, अवधि **महीनों में**, प्रति unit सीटों की संख्या और वैकल्पिक trade code लेता है। नया trade ACTIVE बनता है। |
| विवरण बदलें | `php backend/bin/global-master.php trade update 12 "Demo Trade" DEMO-DGT-01 24 24 DEMO-01` | उदाहरण में ID 12 की unit strength 20 से 24 होती है। सभी जरूरी fields दोबारा दें। आखिरी वैकल्पिक trade code छोड़ने पर उसका पुराना मान साफ हो जाता है। |
| उपयोग बंद करें | `php backend/bin/global-master.php trade status 12 INACTIVE` | नई Trade Unit के dropdown से हटाता है। पहले से जुड़ी units का इतिहास बना रहता है। |
| फिर उपलब्ध करें | `php backend/bin/global-master.php trade status 12 ACTIVE` | Trade को नई entries के लिए फिर उपलब्ध करता है। |
| हटाएँ | `php backend/bin/global-master.php trade delete 12` | किसी Trade Unit या Fee Structure से न जुड़ा trade स्थायी रूप से हटाता है। |

Trade name की सीमा 200 bytes और दोनों codes की सीमा 50 bytes है। DGT code और दिया गया वैकल्पिक trade code अपनी-अपनी column में unique होने चाहिए। अवधि और unit strength दोनों 1 से 65535 के बीच पूर्णांक होने चाहिए।

### Shift · `shifts`

| काम | PowerShell command | असर |
|---|---|---|
| सूची देखें | `php backend/bin/global-master.php shift list` | हर shift का ID, shift number, नाम और status दिखाता है। |
| Shift बनाएँ | `php backend/bin/global-master.php shift create 1 "Morning Shift"` | Shift number 1 को दिए गए नाम से ACTIVE बनाता है। |
| विवरण बदलें | `php backend/bin/global-master.php shift update 7 1 "First Shift"` | ID 7 की shift का number 1 रखकर नाम बदलता है। ID के बाद number और नाम दोनों जरूरी हैं। |
| उपयोग बंद करें | `php backend/bin/global-master.php shift status 7 INACTIVE` | नई ITSU mapping के लिए shift का चयन बंद करता है। |
| फिर उपलब्ध करें | `php backend/bin/global-master.php shift status 7 ACTIVE` | Shift फिर ITSU dropdown में उपलब्ध होती है। |
| हटाएँ | `php backend/bin/global-master.php shift delete 7` | ITSU से न जुड़ी shift स्थायी रूप से हटाता है। |

Shift number पूरे ERP में unique और 1 से 65535 के बीच पूर्णांक होना चाहिए। Shift name की सीमा 100 bytes है। Spaces वाले नाम को double quotes में रखें।

### Academic Year · `academic_years`

| काम | PowerShell command | असर |
|---|---|---|
| सूची देखें | `php backend/bin/global-master.php year list` | सभी shared Academic Years के ID, dates और status दिखाता है। |
| Year बनाएँ | `php backend/bin/global-master.php year create 2026-2027 2026-08-01 2027-07-31` | Year code, start date और end date से एक global record बनाता है। शुरुआती status PLANNED होता है। |
| विवरण सुधारें | `php backend/bin/global-master.php year update 4 2026-2027 2026-08-01 2027-08-15` | उदाहरण में ID 4 की end date बदलती है। Code और दोनों dates दोबारा दें। |
| चालू चिह्नित करें | `php backend/bin/global-master.php year status 4 ACTIVE` | Shared year का status ACTIVE करता है। |
| पूरा चिह्नित करें | `php backend/bin/global-master.php year status 4 COMPLETED` | Shared year का status COMPLETED करता है। Batch या enrollment का status अलग से manage होता है। |
| नियोजित चिह्नित करें | `php backend/bin/global-master.php year status 4 PLANNED` | Shared year का status PLANNED करता है। |
| हटाएँ | `php backend/bin/global-master.php year delete 4` | किसी Batch या Batch Course Year से न जुड़ा Academic Year स्थायी रूप से हटाता है। |

Year code पूरे ERP में unique और `YYYY-YYYY` format में होना चाहिए। दोनों dates `YYYY-MM-DD` format में दें। End date, start date के बाद होनी चाहिए। Batch की training dates institute अपने Course Year plan में भरता है।

### परिणाम और सामान्य errors

- `list` ID के क्रम में JSON देता है। खाली table का परिणाम `[]` है। बदलाव की पुष्टि के लिए उसी master की `list` दोबारा चलाएँ।
- `Unknown … ID` मिलने पर उसी master की सूची से सही ID लें। Duplicate value मिलने पर मौजूदा record का ID देखें। Inactive trade या shift को फिर इस्तेमाल करना हो तो `status` से ACTIVE करें।
- `Record is in use` का अर्थ है कि किसी institute का record इस master से जुड़ा है। ऐसे में केवल `status` बदला जा सकता है। `update` और `delete` दोनों रुकते हैं।
- Status ऊपर दिए गए uppercase में लिखें। सफल command का exit code `0` है। Error पर message मिलता है और exit code `1` होता है। PowerShell में तुरंत बाद `$LASTEXITCODE` से जाँचें।

## Sources of truth

- [Master Blueprint](docs/MASTER_BLUEPRINT.md)
- [Master Workflow](docs/MASTER_WORKFLOW.md)
- [Project Structure](docs/PROJECT_STRUCTURE.md)
- [Backend API Contract](docs/API_CONTRACT.md)
- [Authentication Blueprint](docs/modules/authentication/BLUEPRINT.md) / [Workflow](docs/modules/authentication/WORKFLOW.md)
- [Fee Management Blueprint](docs/modules/fee-management/BLUEPRINT.md) / [Workflow](docs/modules/fee-management/WORKFLOW.md)
- [Admission Blueprint](docs/modules/admission/BLUEPRINT.md) / [Workflow](docs/modules/admission/WORKFLOW.md)
- [Examination and Certification Blueprint](docs/modules/examination/BLUEPRINT.md) / [Workflow](docs/modules/examination/WORKFLOW.md)
- Proposed consolidated DDL: [backend/database/schema.sql](backend/database/schema.sql)

## Current implementation

- **Backend:** PHP API for authentication and account setup, institute creation, core masters, Academic Years, batches, admission/enrollment, exams/certificates and fee workflows. The SQL file is proposed DDL and must be applied to a configured MySQL database before use. See [backend README](backend/README.md) for routes and setup.
- **Connected frontend:** login, invite activation, password reset-token use, sign-out and institute selection; first-institute setup; CTS trades, trade units, shifts, ITSU, Academic Years, batches, institute Course Year plans and training-date history, admission applications/decisions, and enrollment completion/withdrawal/cancellation; exam attempts, subject results and reasoned result corrections, plus certificates; fee setup, account opening, payments, adjustments, waivers, refunds, reversals and cash drawers.
- **Preview-only frontend:** `/ui`; it stores local drafts only. The protected `/app` includes account drill-down history and read-only receipt/fee-ledger registers. The access screen reads live context; a Principal with `users.manage` can grant/revoke Administrator memberships. Invitations and global permission grants remain trusted CLI operations.
- **Not part of the current implementation:** database migrations, external email delivery, unsupported admission fields such as APAAR consent, and some enrollment correction/state transitions. Training dates are institute-managed course-year records; this ERP does not publish or administer DGT calendars.

The protected `/app` routes use the backend session and CSRF contract. The server enforces permission checks and institute boundaries; frontend checks are never security controls. `/ui` is a separate non-authenticated preview that does not persist data.

