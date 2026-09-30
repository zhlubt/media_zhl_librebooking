<?php

require_once(ROOT_DIR . 'lib/Application/Zhl/ZhlVorlauf.php');

/**
 * ZHL-Variante der nativen Vorlauf-Regel: prüft gegen die um die ZHL-Toleranz entspannte Frist
 * statt gegen `min_notice_time_add` auf die Minute. Begründung + Toleranzquelle: {@see ZhlVorlauf}.
 *
 * Bewusst als Unterklasse mit zwei überschriebenen Hooks — die native Klasse bleibt unangetastet,
 * damit ein Upstream-Merge sie nicht neu verhandeln muss. Registriert in PreReservationFactory.
 */
class ZhlResourceMinimumNoticeRuleAdd extends ResourceMinimumNoticeRuleAdd
{
    /**
     * Frist ganz abgeschaltet, wenn die Toleranz sie aufzehrt — sonst würde die Basisklasse
     * mit `minStartDate = jetzt` prüfen und damit eine fremde Regel (keine Buchung in der
     * Vergangenheit) unter der Vorlauf-Fehlermeldung durchsetzen.
     *
     * @param BookableResource $resource
     * @return bool
     */
    protected function EnforceMinimumNotice($resource)
    {
        return parent::EnforceMinimumNotice($resource) && $this->EffektiveSekunden($resource) > 0;
    }

    /**
     * @param BookableResource $resource
     * @return TimeInterval
     */
    protected function GetMinimumNotice($resource)
    {
        return TimeInterval::Parse($this->EffektiveSekunden($resource));
    }

    /**
     * @param BookableResource $resource
     * @return int
     */
    private function EffektiveSekunden($resource): int
    {
        $raw = (int)parent::GetMinimumNotice($resource)->TotalSeconds();
        return ZhlVorlauf::EffektiverVorlauf((int)$resource->GetId(), $raw);
    }
}
