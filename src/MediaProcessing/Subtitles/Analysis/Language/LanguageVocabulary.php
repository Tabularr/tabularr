<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * The common words of each language that shares a script with others.
 *
 * Each list holds the pronouns, articles, particles, auxiliaries and stock replies of spoken
 * dialogue, because subtitles are speech. A list stays near one hundred words, since a longer
 * list for one language would win hits by length rather than by fit. Words that set a language
 * apart from a close neighbor are kept on purpose, such as `meg` and `mig` for Norwegian and
 * Danish or `što` and `šta` for Croatian and Serbian.
 *
 * The words are written here from general knowledge of each language rather than copied from a
 * corpus, and `TextLanguageDetector` normalizes them with the same rules it applies to text.
 */
final class LanguageVocabulary
{
    /** @var array<string, array{WritingSystem, string}> */
    private const array WORDS = [
        'EN' => [WritingSystem::Latin, "the a an and or but if so of to in on at for with from by about up out into over
            i you he she it we they me him her us them my your his its our their this that these those what who where
            when why how which is are was were be been am have has had do does did will would can could should must not
            no yes just now then here there very too all some any don't it's i'm you're that's can't won't i'll didn't
            doesn't isn't what's let's we're they're he's she's there's i've okay oh well right know think want get
            going got come like look see say tell gonna really something nothing back than because never more much
            good sorry please thank thanks hey"],
        'ES' => [WritingSystem::Latin, "de la que el en y a los se del las un por con no una su para es al lo como más
            pero sus le ya o este sí porque esta cuando muy sin sobre también me hasta hay donde quien desde todo nos
            todos uno les ni ese eso ellos esto mí qué yo otro él esa mucho nada ella algo nosotros mi tú te ti tu
            usted ustedes está estoy estás están soy eres somos son era fue ha he has han tengo tiene tienes puedo
            puede vamos voy va bien aquí ahí allí ahora así dónde cómo quién nunca siempre entonces gracias sé sabes
            creo quiero hacer bueno verdad señor vale hola oye mira claro favor"],
        'PT' => [WritingSystem::Latin, "de a o que e do da em um para é com não uma os no se na por mais as dos como mas
            foi ao ele das tem à seu sua ou ser quando muito há nos já está eu também só pelo pela até isso ela sem
            mesmo ter quem nas me esse eles estão você essa nem meu minha nós tenho lhe dele tu te vocês meus teu tua
            nosso nossa isto aqui ali agora então sim bem obrigado obrigada vamos vou vai estou sou são estava fazer
            sei acho quero porque onde nada tudo coisa senhor olha certo ainda nunca sempre pode posso precisa gente
            tá cara"],
        'GL' => [WritingSystem::Latin, "o a os as de do da dos das e que en no na nos nas un unha uns unhas é non se por
            para con co coa máis pero mais como eu ti el ela nós vós eles elas me te lle lles vos meu miña teu túa seu
            súa noso nosa isto iso aquilo este esta ese esa aquí aí alí agora entón xa moi ben sen tamén cando onde
            quen porque estou está están son era foi ten teño podo pode vou vai imos sei creo quero facer nada todo
            algo nunca sempre grazas si señor home muller dende ata despois antes ao á aos ás polo pola cun cunha dun
            dunha nun nunha"],
        'CA' => [WritingSystem::Latin, "de la que el i a en les els un per no una es amb del al com més però és ho hi ja
            jo tu ell ella nosaltres vosaltres ells elles em et ens us li meu meva teu teva seu seva aquest aquesta
            això allò aquí allà ara doncs molt bé sense també quan on qui què perquè estic està estan sóc som són era
            va vaig has ha hem heu han tinc té puc pot vull fer res tot mai sempre gràcies sí senyor d' l' m' t' s' n'
            anem vinga sisplau"],
        'FR' => [WritingSystem::Latin, "de la le et les des en un du une que est pour qui dans a par plus pas au sur ne
            se ce il sont mais on ou avec son aux tout nous sa elle vous je tu me te moi toi lui leur eux mon ton ma
            ta mes tes ses nos vos ça cela oui non bien très ici là alors donc comme quoi pourquoi comment où quand
            rien jamais toujours encore aussi peut suis es sommes êtes était été être avoir ai as avons avez ont fait
            faire va vais allez allons veux sais crois merci monsieur madame voilà peu même chose y c'est j'ai d' l'
            j' c' qu' n' s' m' t' ils elles cette cet ces dit faut"],
        'IT' => [WritingSystem::Latin, "di e il la che a per un in è non una i le del della si da con lo mi ti ci vi gli
            ma come se più anche al alla ho ha hai abbiamo hanno sono sei siamo era stato essere avere io tu lui lei
            noi voi loro mio mia tuo tua suo sua nostro questo questa quello quella cosa qui qua lì là ora adesso
            allora poi già molto bene sì no grazie perché dove quando chi niente nulla tutto tutti mai sempre ancora
            solo posso puoi può voglio vuoi so sai fare fatto vado andiamo dai signore dell' l' un' c'è nel nella dei
            delle degli sul sulla"],
        'RO' => [WritingSystem::Latin, "și în de la a pe cu nu că o un este e să mai din pentru ce se care sunt am ai
            are avem au eu tu el ea noi voi ei ele mă te îl ne vă îi le mi îmi îți lui meu mea tău său nostru acest
            această asta ăsta aia ăla aici acolo acum atunci doar foarte bine da mulțumesc unde când cine cum nimic
            tot toți toate niciodată mereu încă poate pot vreau știu fi fost era face fac mergem domnule dar sau dacă
            fără după despre până nici ceva cineva ești suntem sînt haide"],
        'PL' => [WritingSystem::Latin, "nie to się w na i z że jest do co jak tak ale a o ja ty on ona ono my wy oni
            one mnie mi cię ci go mu jej nas was ich im ten ta te tego tym tu tutaj tam teraz już jeszcze tylko
            bardzo dobrze dziękuję dlaczego gdzie kiedy kto czy nic wszystko nigdy zawsze może mogę chcę wiem być był
            była było jestem jesteś jesteśmy są mam masz ma mamy mają idę chodź pan pani proszę przez po od za dla
            bez przy pod nad jego moje mój moja twój twoja sobie siebie więc bo jeśli gdy też no coś ktoś żeby będzie"],
        'CS' => [WritingSystem::Latin, "a se na to je v že s z do o k i jsem jsi jsme jste jsou byl byla bylo být mám
            máš má máme mají já ty on ona ono my vy oni mě mi tě ti ho mu jí nás vás jich jim ten ta tady tam teď
            už ještě jen jenom moc velmi dobře ano jo ne nic děkuji děkuju díky proč kde kdy kdo co jak všechno nikdy
            vždycky možná můžu můžeš chci vím víš dělat jdu pojď pane paní prosím protože ale nebo když jestli taky
            také něco někdo aby bude budu tak tohle takže jako mít pro od po za bez při pod nad jeho můj moje tvůj
            sebe si"],
        'SK' => [WritingSystem::Latin, "a sa na to je v že s z do o k i som si sme ste sú bol bola bolo byť mám máš
            má máme majú ja ty on ona ono my vy oni ma mi ťa ti ho mu jej nás vás ich im ten tá tie tu tam teraz už
            ešte len veľmi dobre áno hej nie nič ďakujem prečo kde kedy kto čo ako všetko nikdy vždy možno môžem
            môžeš chcem viem vieš robiť idem poď pane pani prosím pretože ale alebo keď ak tiež niečo niekto aby
            bude budem tak toto takže mať pre od po za bez pri pod nad jeho môj moje tvoj tvoje seba"],
        'HU' => [WritingSystem::Latin, "a az és hogy nem is egy meg de van volt már csak még mint ez azt ezt én te ő mi
            ti ők engem téged neked nekem neki igen jó jól itt ott most akkor mert miért hol mikor ki mit hogyan
            semmi minden soha mindig talán tudom tudod akarok akarom kell lesz vagyok vagy vagyunk vannak nincs sem
            szia köszönöm kérem uram ha fel el be le rá hát persze nagyon valami valaki amit aki ami lehet tudok
            gyere menj jössz sok úgy így ezért azért olyan ilyen velem veled vele rendben"],
        'FI' => [WritingSystem::Latin, "ja on ei se että en et oli ole olen olet olemme olette ovat minä sinä hän me te
            he mä sä mitä mikä missä miksi milloin kuka miten kun jos mutta tai nyt sitten täällä siellä tässä siinä
            vain niin jo vielä myös hyvin hyvä kyllä joo kiitos anteeksi tämä tuo sen sitä tätä minun sinun hänen
            meidän teidän heidän minua sinua häntä meitä teitä heitä mulle sulle voi voin voit haluan tiedän tiedät
            pitää täytyy mennään tule tee kaikki mitään jotain joku koskaan aina ehkä no vaan kanssa ennen jälkeen
            ilman kuin eikö onko oletko olin ollut olla"],
        'ET' => [WritingSystem::Latin, "ja on ei see et ma sa ta me te nad mina sina tema meie teie nemad mida mis kus
            miks millal kes kuidas kui aga või nüüd siis siin seal ainult nii juba veel ka hästi hea jah jaa aitäh
            tänan vabandust too selle seda minu sinu mulle sulle talle meid teid neid mind sind teda olen oled oleme
            olete olid oli olnud olla saan saad tahan tean tead peab pean lähme tule tee kõik midagi keegi kunagi
            alati võib mitte kas noh koos enne pärast ilma sest"],
        'SV' => [WritingSystem::Latin, "jag du han hon den det vi ni de mig dig honom henne oss er dem min mitt mina din
            ditt dina sin sitt vår deras är var har hade vara varit ha kan kunde ska skulle vill ville måste får gör
            göra gå kom kommer inte nej ja och att i på för med om till av från men så som när där här nu då vad
            vem varför hur vilken något inget ingen allt alla aldrig alltid bara också mycket bra tack hej okej
            kanske en ett vet tror säger sa ut upp igen lite mer än efter innan utan nåt sån sånt"],
        'DA' => [WritingSystem::Latin, "jeg du han hun den det vi i de mig dig ham hende os jer dem min mit mine din dit
            dine sin sit vores jeres deres er var har havde være været have kan kunne skal skulle vil ville må får
            gør gøre gå kom kommer ikke nej ja og at på for med om til af fra men så som når hvor her nu da hvad
            hvem hvorfor hvordan hvilken noget intet ingen alt alle aldrig altid bare også meget godt tak hej okay
            måske en et ved tror siger sagde ud op igen lidt mere end efter før uden sådan nogen blive blev bliver
            jo lige hvis nok der"],
        'NB' => [WritingSystem::Latin, "jeg du han hun den det vi dere de meg deg ham henne oss dem min mitt mine din
            ditt dine sin sitt vår vårt deres er var har hadde være vært ha kan kunne skal skulle vil ville må får
            gjør gjøre gå kom kommer ikke nei ja og at på for med om til av fra men så som når hvor her nå da hva
            hvem hvorfor hvordan hvilken noe ingenting ingen alt alle aldri alltid bare også mye veldig bra takk hei
            kanskje en et vet tror sier sa ut opp igjen litt mer enn etter før uten sånn noen bli ble blir jo hvis
            nok der seg"],
        'IS' => [WritingSystem::Latin, "og að ég þú hann hún það við þið þeir þær þau mig þig hana okkur ykkur þá mér
            þér honum henni minn mín mitt þinn þín þitt sinn er var eru voru vera verið hef hefur höfum hafa hafði
            get getur geta vil vilt vill ekki nei já í á fyrir með um til af frá en svo sem þegar hvar hér þar núna
            nú hvað hver hvers hvernig eitthvað ekkert enginn allt allir aldrei alltaf bara líka mjög vel takk halló
            kannski einn ein eitt veit held segir sagði út upp aftur smá meira eftir áður án þetta þessi þessu
            hérna gerðu"],
        'DE' => [WritingSystem::Latin, "der die das und ist nicht ich du er sie es wir ihr mich dich ihn uns euch mir dir
            ihm ihnen mein meine dein deine sein seine ein eine einen einem einer den dem des zu in mit auf für von
            an aus bei nach über um wie was wer wo warum wann weil wenn dass aber oder doch ja nein nur noch schon
            auch sehr gut hier da jetzt dann so mal nichts alles immer nie vielleicht kann kannst können muss musst
            müssen will willst wollen habe hast hat haben bin bist sind seid war waren wird werden weiß danke bitte
            gibt geht komm los sich man kein keine etwas jemand hallo herr frau also denn ganz wieder"],
        'NL' => [WritingSystem::Latin, "de het een en van ik je jij u hij zij ze we wij jullie mij me jou hem haar ons
            hen hun mijn jouw zijn is was ben bent waren heb hebt heeft hebben had niet geen wel ja nee dat die dit
            deze wat wie waar waarom wanneer hoe in op met voor naar aan uit bij om over door te maar of als want dus
            toch nog al ook heel erg goed hier daar nu dan zo niets niks alles altijd nooit misschien kan kun kunnen
            moet moeten wil willen zal zou weet dank bedankt alsjeblieft oké gaat gaan kom er iets iemand meneer
            mevrouw even echt zeg"],
        'TR' => [WritingSystem::Latin, "bir bu ve de da ne ben sen o biz siz onlar beni seni onu bizi sizi bana sana ona
            bize size benim senin onun bizim sizin var yok değil mi mı mu mü için ile gibi çok daha en ama fakat
            çünkü eğer ya evet hayır tamam şimdi sonra önce burada orada şey her hiç hep belki neden niye nerede kim
            nasıl hadi lütfen teşekkürler teşekkür sağol efendim bey hanım iyi kötü olur oldu olmak yap git gel
            biliyorum biliyor istiyorum misin musun kadar şu bunu şunu bunun zaten artık bile sadece tabii işte bak
            peki abi"],
        'ID' => [WritingSystem::Latin, "tidak saya aku kamu kau apa ini itu yang dan di ke dari akan sudah ada dengan untuk
            kita kami dia mereka tahu juga tapi kalau jika sangat lagi begitu bagaimana kenapa mengapa siapa mana
            sekarang belum hanya saja baik terima kasih pergi semua orang anda tak boleh bukan lebih sama oleh banyak
            seperti lihat baru pun masih kalian sini situ sana adalah apakah jangan mungkin tolong bisa karena harus
            mau bilang ayo uang dong kok sih nggak gak enggak banget sedang teman mobil nomor telepon pikir bicara
            sebentar memberitahu begini kayak"],
        'MS' => [WritingSystem::Latin, "tidak saya aku kamu kau apa ini itu yang dan di ke dari akan sudah ada dengan untuk
            kita kami dia mereka tahu juga tapi kalau jika sangat lagi begitu bagaimana kenapa mengapa siapa mana
            sekarang belum hanya saja baik terima kasih pergi semua orang anda tak boleh bukan lebih sama oleh banyak
            seperti lihat baru pun masih kalian sini situ sana adalah apakah jangan mungkin tolong awak nak dah cik
            encik betul cakap macam mesti ayuh tengok sahaja kerana mahu bila sekejap kawan kereta nombor telefon
            fikir bercakap beritahu jom okey"],
        'TL' => [WritingSystem::Latin, "ang ng sa na ko mo ako ka siya hindi ito at mga ba lang po naman kung ikaw tayo
            kami sila niya natin namin nila yan yun iyan iyon dito diyan doon may wala ano bakit paano saan sino kita
            din rin pa nga talaga gusto kailangan alam oo salamat ay para pero kasi dahil ngayon lahat isang kanya
            akin iyo"],
        'VI' => [WritingSystem::Latin, "không tôi anh em là có của và được này một những cho người với đi gì thì chúng
            ta đã sẽ rồi làm nó ở đó vậy cô biết phải nào đây lại vào ra khi như cũng muốn bạn chị ông bà mình họ
            chuyện nhưng nếu vì sao tại đâu ai thế cái đang còn lắm quá hãy xin cảm ơn vâng dạ ừ chứ nhé"],
        'HR' => [WritingSystem::Latin, "je i u da se na ne to su za a ja ti on ona mi vi oni me te ga mu joj nas vas ih
            im moj moja tvoj tvoja njegov sam si smo ste bio bila bilo biti imam imaš ima imamo što tko gdje kada kad
            zašto kako koji koja ovo ono taj ta ovdje tamo sada sad samo još već vrlo jako dobro hvala molim nešto
            netko ništa nitko sve svi nikad uvijek možda mogu možeš može hoću želim znam znaš moram trebam treba
            idemo hajde gospodine ali ili jer ako kao s sa od do iz o po bez pri li bi će ću ćeš ćemo htio vrijeme
            lijepo dijete vidjeti"],
        'SR' => [WritingSystem::Latin, "je i u da se na ne to su za a ja ti on ona mi vi oni me te ga mu joj nas vas ih
            im moj moja tvoj tvoja sam si smo ste bio bila bilo biti imam imaš ima šta ko gde kada kad zašto kako
            koji ovo ono taj ovde tamo sada sad samo još već vrlo jako dobro hvala molim nešto neko ništa niko sve
            svi nikad uvek možda mogu može hoću želim znam znaš moram treba idemo hajde gospodine ali ili jer ako
            kao sa od do iz o po bez li bi će ću hteo vreme lepo dete videti čoveče"],
        'SL' => [WritingSystem::Latin, "je in v da se na ne to so za a jaz ti on ona mi vi oni me te ga mu ji nas vas
            jih jim moj moja tvoj tvoja sem si smo ste sta bil bila bilo biti imam imaš ima kaj kdo kje kdaj zakaj
            kako kateri ta tukaj tam zdaj sedaj samo še že zelo dobro hvala prosim nekaj nekdo nič nihče vse vsi
            nikoli vedno mogoče morda lahko hočem želim vem veš moram treba gremo gospod ampak ali ker če kot s z od
            do iz o po brez pri bi bo bom boš bomo ni nisem pa tudi"],
        'LT' => [WritingSystem::Latin, "ir yra ne kad tai aš tu jis ji mes jūs jie jos mane tave jį ją mus jus juos man
            tau jam jai mums jums jiems mano tavo jo mūsų jūsų jų buvo būti esu esi esame esate turiu turi turime ką
            kas kur kada kodėl kaip kuris šis ši tas ta čia ten dabar tada tik dar jau labai gerai taip ačiū prašau
            atsiprašau kažkas niekas viskas visi niekada visada galbūt gal galiu gali noriu nori žinau žinai reikia
            eime pone bet arba nes jei jeigu su nuo iki iš apie po be prie į ant už per ar bus nėra nieko kažką dėl"],
        'LV' => [WritingSystem::Latin, "un ir ne ka tas tā es tu viņš viņa mēs jūs viņi viņas mani tevi viņu mūs viņus
            man tev viņam viņai mums jums viņiem mans mana tavs tava mūsu jūsu bija būt esmu esi esam esat kas ko kur
            kad kāpēc kā kurš šis šī šeit tur tagad tad tikai vēl jau ļoti labi jā paldies lūdzu atvainojiet piedod
            neviens nekas viss visi nekad vienmēr varbūt varu vari var gribu gribi zinu zini vajag ejam kungs bet
            vai jo ja ar no līdz uz par pie pēc bez pa būs nav neko kaut arī"],
        'EU' => [WritingSystem::Latin, "eta da ez bat ere baina edo ni zu hura gu zuek haiek nik zuk hark guk niri zuri
            hari guri nire zure bere gure haien naiz zara gara dira zen izan dut duzu du dugu dute nuen zuen dago
            daude nago zer nor non noiz zergatik nola zein hau hori hemen hor han orain gero bakarrik oraindik jada
            oso ondo bai eskerrik asko mesedez barkatu zerbait norbait ezer inor dena guztiak inoiz beti agian
            dezaket nahi dakit badakit behar goazen jauna baino beraz ba al egin joan etorri ikusi esan kaixo"],
        'RU' => [WritingSystem::Cyrillic, "и в не на я что он с это а как но она так его все ты к у же вы за бы по
            только её мне было вот от меня ещё нет о из ему теперь когда даже ну ли если уже или ни быть был него
            до вас опять вам ведь там потом себя ничего ей может они тут где есть надо ней для мы тебя их чем была
            сам без чего тоже себе под будет тогда кто этот того потому этого какой здесь один мой чтобы сейчас
            были куда зачем никогда можно после больше тот через эти нас про всего много хорошо лучше нельзя
            такой всегда конечно да спасибо пожалуйста знаю хочу давай почему тебе прости извините"],
        'UK' => [WritingSystem::Cyrillic, "і й в у не на я що він з це а як але вона так його все ти до вже ви за б би
            по тільки її мені було ось від мене ще ні немає о про із йому тепер коли навіть ну якщо або бути був
            була були нього вас там потім себе нічого їй може вони тут де є треба для ми тебе їх чим сам без чого
            теж також собі під буде тоді хто цей того тому цього який яка один мій моя щоб зараз куди навіщо
            ніколи можна після більше той через ці нас дуже добре дякую знаю хочу давай чому тобі вибач пане
            гаразд чи"],
        'BG' => [WritingSystem::Cyrillic, "и в не на аз че той с това а как но тя така го всичко ти към вие за би по
            само я ми беше ето от мен още няма му сега когато дори ами ако или ни него до вас там после нищо може
            те тук къде е трябва нея ние теб тях сам без какво също си под ще тогава кой този защото какъв един мой
            моя никога при след над повече през тези нас много добре да благодаря моля знам искам хайде защо
            съжалявам господине съм сме сте са бях имам има нещо някой всички винаги вече просто"],
        'SR_CYRL' => [WritingSystem::Cyrillic, "је и у да се на не то су за а ја ти он она ми ви они ме те га му јој
            нас вас их им мој моја твој твоја сам си смо сте био била било бити имам имаш има шта ко где када кад
            зашто како који ово оно тај овде тамо сада сад само још већ врло јако добро хвала молим нешто неко
            ништа нико све сви никад увек можда могу може хоћу желим знам знаш морам треба идемо хајде господине
            али или јер ако као са од до из о по без ли би ће ћу"],
        'MK' => [WritingSystem::Cyrillic, "и во не на јас дека тој со ова а како но таа така го сѐ ти кон вие за би по
            само ја ми беше еве од мене уште нема му сега кога дури ако или ни биде него до вас таму потоа ништо
            може тие тука каде е треба неа ние тебе нив сам без што исто си под ќе тогаш кој овој тоа зошто каков
            еден мој моја никогаш при над повеќе преку овие нас многу добро да благодарам фала знам сакам ајде
            извини господине сум сме сте се бев имам има нешто некој сите секогаш веќе"],
        'MN' => [WritingSystem::Cyrillic, "би чи тэр энэ бол байна байсан юу яагаад хаана хэзээ хэн яаж бид та тэд
            миний чиний түүний биш үгүй тийм за баярлалаа одоо дараа энд тэнд бас их сайн муу гэж гэхдээ бүх нь
            юм бэ вэ уу үү болно болохгүй хийх явах ирэх мэдэхгүй мэдэж"],
        'AR' => [WritingSystem::Arabic, "في من على إلى أن لا ما هذا هذه هو هي أنا أنت نحن هم كان لقد قد لم لن ماذا
            لماذا كيف أين متى هل نعم كلا حسنا شكرا أرجوك الآن هنا هناك كل شيء أي مع عن ذلك تلك إنه إنها إن أو ثم
            لكن يا سيد عندما إذا لو فقط أيضا جدا بعد قبل كنت يكون يمكن أريد أعرف أعلم لديك لدي ليس لست به بها له
            لها لك لي منذ حتى بين عليك علي دعني هيا تعال اذهب أنتم إنني أنني كما التي الذي الذين هكذا"],
        'FA' => [WritingSystem::Arabic, "است این که را با از به در من تو او ما شما آنها چی چه چرا کجا کی چطور بله نه
            خب ممنون لطفا حالا اینجا آنجا همه چیزی هیچ یک هم ولی اما اگر وقتی فقط خیلی خوب بود هست نیست باشه
            میخوام می دارم داری داره کن برو بیا آقا خانم بعد قبل باید میتونم میدونم نمیدونم چیه کنم شد شده بودم
            اون"],
        'HI' => [WritingSystem::Devanagari, "है हैं का की के में से को और यह वह मैं तुम आप हम वे नहीं क्या क्यों कहाँ
            कब कौन कैसे हाँ ना ठीक धन्यवाद शुक्रिया अब यहाँ वहाँ सब कुछ एक भी लेकिन पर अगर जब सिर्फ बहुत अच्छा था
            थी थे हो होगा मुझे तुम्हें उसे हमें मेरा मेरी तेरा तुम्हारा उसका हमारा चलो जाओ आओ सर जी रहा रही रहे
            करो कर गया गई सकता सकते चाहिए चाहता मत तो ही ने इस उस कोई"],
    ];

    /**
     * Each language's words by the script they are written in.
     *
     * Serbian appears twice because it is written in both Latin and Cyrillic, and both lists
     * answer `SR`.
     *
     * @return list<array{language: string, script: WritingSystem, words: list<string>}>
     */
    public function lists(): array
    {
        $lists = [];
        foreach (self::WORDS as $key => [$script, $words]) {
            $lists[] = [
                'language' => $key === 'SR_CYRL' ? 'SR' : $key,
                'script' => $script,
                'words' => preg_split('/\s+/u', trim($words), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            ];
        }

        return $lists;
    }
}
