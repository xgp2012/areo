<?php

namespace App\Mail;

use App\Support\Branding;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * 节点掉线告警，发给运营者。
 *
 * 一封邮件列出**所有**掉线节点，而不是每个节点发一封：凌晨三点掉十个节点
 * 换来十封邮件，只会让人把告警规则关掉。
 */
final class NodeOfflineAlert extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array{id:int, name:string, host:string, last_seen_at:string}>  $nodes
     */
    public function __construct(
        public readonly array $nodes,
        public readonly int $thresholdMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: sprintf('[%d 个节点掉线] · %s', count($this->nodes), Branding::name()),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.node-offline',
            with: [
                'nodes' => $this->nodes,
                'thresholdMinutes' => $this->thresholdMinutes,
                'siteName' => Branding::name(),
                'nodesUrl' => url(route('admin.nodes.index', [], false)),
            ],
        );
    }
}
