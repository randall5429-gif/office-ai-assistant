# Backend

The Laravel application: the dashboard, the chat, the assistant, reminders, forms and the ComSec copy. Start with the [README](../README.md).

## Layout

| Folder | What is in it |
| --- | --- |
| `app/Assistant` | The assistant: the Claude tool loop (`Assistant.php`), precedents, company lookups, the chat log |
| `app/Documents` | Drafting documents as Word and PDF, final copies, mail merge, company folders in Google Drive |
| `app/Forms` | Filling Word forms, saved forms, rebuilding PDF forms in Word |
| `app/Reminders` | Planning and sending the FS and AR & BO reminders |
| `app/Comsec`, `app/Companies` | The read-only copy of ComSec's database, the Master Listing, company records |
| `app/WhatsApp` | WhatsApp messages in and out |
| `app/Jobs` | Background work: replies (`ProcessConversation`), form runs, mail merges |
| `app/Http/Controllers` | The dashboard, the test chat, the WhatsApp webhook, the worker's API |
| `resources/precedents` | The office's precedents, one Markdown file per matter |
| `resources/prompts/assistant.md` | The assistant's instructions |
| `resources/views` | The dashboard, the chat and the reminder letters |
| `resources/scripts` | Word conversion and PDF tools used on the AI PC |
| `tests/Feature` | The tests (all data invented) |

## Running

On the AI PC: `setup-ai-pc.cmd` once, then `start-backend.cmd`. Everything is in this folder: settings in `.env` (listed in `.env.example`), the database in `database\database.sqlite`, files in `storage\`.

To work on it elsewhere:

```bash
composer install
```

```bash
php artisan test
```
