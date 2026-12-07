<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

/**
 * Lines of everyday dialogue in a few languages, enough of them for the language detector to be
 * sure, written as an SRT, for the tests of the New Subtitles page's language alert.
 */
final class DialogueInLanguages
{
    public const array ENGLISH = [
        "I don't know what you want me to say about it.", 'We should go back to the house before it gets dark.',
        'Did you see where he put the keys?', 'She said that she would call us when they get there.',
        'This is the last time I am going to ask you nicely.', 'What are you doing here so late at night?',
        'I think we need to talk about what happened yesterday.', 'You never told me that you had a brother.',
        'Come on, we have to get out of here right now.', 'Why would anyone want to do something like that?',
        'It was the best day of my life, and you were not there.', 'Can you tell me how to get to the station?',
    ];

    public const array FRENCH = [
        'Je ne sais pas ce que tu veux que je dise.', 'Nous devrions rentrer à la maison avant la nuit.',
        'Est-ce que tu as vu où il a mis les clés ?', "Elle a dit qu'elle nous appellerait quand ils seront là.",
        "C'est la dernière fois que je te le demande gentiment.", "Qu'est-ce que tu fais ici si tard le soir ?",
        "Je pense qu'il faut parler de ce qui s'est passé hier.", "Tu ne m'as jamais dit que tu avais un frère.",
        "Allez, il faut partir d'ici tout de suite.", "Pourquoi est-ce que quelqu'un voudrait faire une chose pareille ?",
        "C'était le plus beau jour de ma vie, et tu n'étais pas là.", 'Est-ce que tu peux me dire comment aller à la gare ?',
    ];

    public const array SPANISH = [
        'No sé qué quieres que te diga sobre eso.', 'Deberíamos volver a la casa antes de que oscurezca.',
        '¿Viste dónde puso las llaves?', 'Ella dijo que nos llamaría cuando lleguen.',
        'Es la última vez que te lo pido por las buenas.', '¿Qué haces aquí tan tarde por la noche?',
        'Creo que tenemos que hablar de lo que pasó ayer.', 'Nunca me dijiste que tenías un hermano.',
        'Vamos, tenemos que salir de aquí ahora mismo.', '¿Por qué alguien querría hacer algo así?',
        'Fue el mejor día de mi vida, y tú no estabas allí.', '¿Me puedes decir cómo llegar a la estación?',
    ];

    public const array ROMANIAN = [
        'Nu știu ce vrei să îți spun despre asta.', 'Ar trebui să ne întoarcem acasă înainte să se întunece.',
        'Ai văzut unde a pus cheile?', 'Ea a spus că ne va suna când ajung acolo.',
        'Este ultima dată când te rog frumos.', 'Ce faci aici atât de târziu în noapte?',
        'Cred că trebuie să vorbim despre ce s-a întâmplat ieri.', 'Nu mi-ai spus niciodată că ai un frate.',
        'Hai, trebuie să plecăm de aici chiar acum.', 'De ce ar vrea cineva să facă așa ceva?',
        'A fost cea mai frumoasă zi din viața mea, și tu nu erai acolo.', 'Poți să îmi spui cum ajung la gară?',
    ];

    /**
     * An SRT of the lines, each four times, one cue every thirty seconds from the second second.
     *
     * @param list<string> $lines
     */
    public static function srt(array $lines, int $times = 4): string
    {
        $out = '';
        $number = 1;
        $start = 2;
        for ($round = 0; $round < $times; $round++) {
            foreach ($lines as $line) {
                $out .= $number . "\n" . self::stamp($start) . ' --> ' . self::stamp($start + 2) . "\n" . $line . "\n\n";
                $number++;
                $start += 30;
            }
        }

        return $out;
    }

    private static function stamp(int $seconds): string
    {
        return sprintf('%02d:%02d:%02d,000', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
    }
}
