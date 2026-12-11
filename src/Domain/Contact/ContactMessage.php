<?php
declare(strict_types=1);
namespace App\Domain\Contact;
use App\Domain\Song\Song;
use App\Domain\User\User;
use Doctrine\ORM\Mapping as ORM;
#[ORM\Entity(repositoryClass: ContactMessageRepository::class)]
#[ORM\Table(name:'contact_messages')]
/**
 * Message déposé via le formulaire de contact.
 *
 * Table associée : contact_messages.
 * Relations : ManyToOne vers User (CASCADE) et vers Song facultatif (SET NULL).
 */
class ContactMessage {
 #[ORM\Id] #[ORM\GeneratedValue] #[ORM\Column] private ?int $id=null;
 #[ORM\ManyToOne(targetEntity:User::class)] #[ORM\JoinColumn(name:'user_id',nullable:false,onDelete:'CASCADE')] private User $user;
 #[ORM\ManyToOne(targetEntity:Song::class)] #[ORM\JoinColumn(name:'song_id',nullable:true,onDelete:'SET NULL')] private ?Song $song;
 #[ORM\Column(length:40)] private string $category; #[ORM\Column(length:180)] private string $subject; #[ORM\Column(type:'text')] private string $message; #[ORM\Column(length:20)] private string $status='pending'; #[ORM\Column] private \DateTimeImmutable $createdAt;
 /** Change le statut d'envoi du message (sent ou failed). */
 public function markSent():self{$this->status='sent';return $this;} public function markFailed():self{$this->status='failed';return $this;}
 /** Initialise le message avec le statut pending et la date de création. */
 public function __construct(User $user,?Song $song,string $category,string $subject,string $message){$this->user=$user;$this->song=$song;$this->category=$category;$this->subject=$subject;$this->message=$message;$this->createdAt=new \DateTimeImmutable();}
}
