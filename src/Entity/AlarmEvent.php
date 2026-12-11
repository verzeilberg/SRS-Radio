<?php
namespace App\Entity;

use App\Repository\AlarmEventRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One Jira alarm as the radio handled it: whether it was broadcast and whether the LED strip
 * came on, so afterwards there is no guessing whether an alarm went off.
 */
#[ORM\Entity(repositoryClass: AlarmEventRepository::class)]
#[ORM\Table(name: 'alarm_event')]
#[ORM\Index(name: 'idx_alarm_event_handled_at', columns: ['handled_at'])]
class AlarmEvent
{
    public const OUTCOME_PLAYED   = 'played';   // broadcast
    public const OUTCOME_RESOLVED = 'resolved'; // ticket already done when the radio got to it
    public const OUTCOME_FAILED   = 'failed';   // no clip, or playback stopped

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 32)]
    private string $ticketKey;

    #[ORM\Column(length: 255)]
    private string $summary;

    #[ORM\Column]
    private \DateTimeImmutable $handledAt;

    #[ORM\Column(length: 16)]
    private string $outcome = self::OUTCOME_FAILED;

    /** DJ broadcast (true) or the bare siren as fallback (false) */
    #[ORM\Column]
    private bool $djBroadcast = false;

    /** "on", "disabled" or the error that kept the strip dark */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $leds = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $note = null;

    public function __construct(string $ticketKey, string $summary)
    {
        $this->ticketKey = mb_substr($ticketKey, 0, 32);
        $this->summary   = mb_substr($summary, 0, 255);
        $this->handledAt = new \DateTimeImmutable();
    }

    public function getId(): ?int                     { return $this->id; }
    public function getTicketKey(): string            { return $this->ticketKey; }
    public function getSummary(): string              { return $this->summary; }
    public function getHandledAt(): \DateTimeImmutable { return $this->handledAt; }
    public function getOutcome(): string              { return $this->outcome; }
    public function isDjBroadcast(): bool             { return $this->djBroadcast; }
    public function getLeds(): ?string                { return $this->leds; }
    public function getNote(): ?string                { return $this->note; }

    public function setOutcome(string $outcome, ?string $note = null): void
    {
        $this->outcome = $outcome;
        if ($note !== null) {
            $this->note = mb_substr($note, 0, 255);
        }
    }

    public function setDjBroadcast(bool $djBroadcast): void { $this->djBroadcast = $djBroadcast; }

    public function setLeds(?string $leds): void
    {
        $this->leds = $leds === null ? null : mb_substr($leds, 0, 255);
    }
}
