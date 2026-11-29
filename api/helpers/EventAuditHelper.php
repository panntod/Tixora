<?php
declare(strict_types=1);
final class EventAuditHelper
{
 public static function record(PDO $db, string $eventId, string $actorId, string $action, string $targetType, ?string $targetId, array $summary): void
 {
  $json = json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  if ($json === false) { throw new RuntimeException('Ringkasan audit tidak dapat dienkode.'); }
  $db->prepare("INSERT INTO event_owner_action_logs(event_id,actor_id,action_type,target_type,target_id,summary) VALUES(:event,:actor,:action,:type,:target,CAST(:summary AS JSONB))")
     ->execute(['event'=>$eventId,'actor'=>$actorId,'action'=>$action,'type'=>$targetType,'target'=>$targetId,'summary'=>$json]);
 }
}
