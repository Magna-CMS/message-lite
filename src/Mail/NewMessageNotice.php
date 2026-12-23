<?php

declare(strict_types=1);

namespace Magna\MessageLite\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "Somebody wrote to you." Deliberately carries no message text: an email is
 * stored in places a private conversation should not be.
 */
final class NewMessageNotice extends Mailable
{
    public function __construct(
        public readonly string $senderName,
        public readonly ?string $subjectLine,
        public readonly ?string $actionUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New message from '.$this->senderName);
    }

    public function content(): Content
    {
        $about = $this->subjectLine === null || $this->subjectLine === '' ? '' : ' about “'.e($this->subjectLine).'”';
        $link = $this->actionUrl === null ? '' : '<p><a href="'.e($this->actionUrl).'">Open the conversation</a></p>';

        return new Content(htmlString: '<p>'.e($this->senderName).' sent you a message'.$about.'.</p>'.$link);
    }
}
