<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * The common words of each language that shares a script with others.
 *
 * Each list holds the pronouns, articles, particles, auxiliaries, and stock replies of spoken
 * dialogue, because subtitles are speech. Every list holds about 300 words, since a longer list for
 * one language would win hits by its length rather than by its fit. A word that two languages say
 * about as often stands in both lists or in neither, so a word that only one of two neighbors lists
 * is a word that tells them apart, such as `meg` and `mig` for Norwegian and Danish.
 *
 * The words were chosen from general knowledge of each language and from how often people use them
 * in short everyday sentences. Names, names of languages, and the nouns of language textbooks are
 * left out. `TextLanguageDetector` normalizes the words with the same rules it applies to text.
 *
 * Beside its words, each list carries the share of a text it must cover before the text is in that
 * language. It lies between what the list covers of news in its own language, the text it covers
 * least, and what it covers of the closest language with no list, so a Spanish list that covers a
 * third of an Asturian text does not make the text Spanish. A list whose words change needs its share
 * measured again.
 *
 * Hebrew and Bengali have a list although their script names them, because other languages write
 * those letters too, and a text that the list does not cover is in one of them.
 */
final class LanguageVocabulary
{
    /** @var array<string, array{WritingSystem, float, string}> */
    private const array WORDS = [
        'EN' => [WritingSystem::Latin, 0.37, "i a an on the is to that you he at in my me do and see go was this she
            his of for with don't they what so know we not didn't it be i'm have think her as like your are did want
            him going about how there very has up if from it's would isn't why can been doesn't when never had
            really who will should good by all come tell said were could can't out back here damn dead gonna gotta
            kill shit wanna yeah get he's you're now than but got over i've our some i'll much where too wasn't say
            something won't us their need into does help anything just any money that's told more far hell oh okay
            sorry please right one everything love them home leave or i'd she's we're door thought look wouldn't bus
            there's what's let's doing time couldn't these aren't car well nothing believe they're still wanted
            happened people those wait day went always lot make today made work morning only haven't way under we'll
            knew because again house must asked done many best off sure water new talk you've better three before
            stop left long you'll shouldn't stay down might drink wants eat life able find hasn't room sad knows
            himself tomorrow saw needs buy bit we've after away little even which ever came take every nobody next
            first used other things its you'd says night took years already live feel friends found let old last ask
            tonight without probably speak trust both tried two job started heard problem he'll looking hope kind
            happy police being guy try yet somebody put looked understand everyone head mean then often around guys
            honey kid lord she'll thank thanks they'll whatever who's yes thing bed soon call together felt happen
            play give hate red week also baby calm dad fell mom rich gave same list wonder parents name win"],
        'ES' => [WritingSystem::Latin, 0.49, "te a la mi es ya de que se el no en este le yo y tu si me al un tú va
            los ha él sé qué una las para lo está por más su con sin vez tiene ella muy son del eso estoy mis has
            tengo fue era sí quiero hacer esta como cuando puedo esto mucho puede hay todo sus cómo soy ser dios
            gracias mierda muerto oye señor mañana quién siempre ahora dónde aquí ellos pero dos tienes nos bien voy
            todos nunca verdad nadie nada dijo dinero algo eres usted cara hola mamá matar papá vale están mí ese
            favor quieres esa solo hombre noche mal estás creo estos casa gusta decir también coche auto carro
            alguien nosotros tiempo vas vamos alguna niño hace necesito porque allí estaba ustedes otro sobre hoy
            antes así bueno tan hasta trabajo mejor puerta vida años pelo hablar día conmigo poco siento ahí puedes
            desde uno sabe ayuda quiere quien vos amigo donde ver haciendo sabes pasó entonces gente todavía tenía
            ven ayer mismo visto hecho cada tres dije tus agua nuevo lugar tarde cuidado cosas cuándo sol después
            muchos contigo cuál tienen tenemos mundo gustaría parece otra había vaya hacerlo año hora demasiado
            entre gran estar padre niños ciudad comprar problema somos vivo buena nuestro aún cuánto sólo tener sea
            mujer deja comer habla cariño chico chicos demonios joder maldita supuesto tranquilo buen nuestra
            corazón durante semana casi personas hermano será fuera dice hizo policía podría días menos hijo muchas
            estamos feliz madre grande frío guerra iba pasa mira horas salud espero dio sola padres quería realmente
            historia música miedo diez fiesta nueva joven libros amigos persona venir dicho gustan haber saber
            médico teléfono todas veces vivir cuenta carta difícil fui raro hemos estado camino hermana haya morir
            apenas aquella basta calma digo querido tesoro vete encontrar mesa sois pensé tele puso hago edad oro"],
        'PT' => [WritingSystem::Latin, 0.35, "te a e da não o de que você se no na é eu em vai ele me do uma um isso
            os para está por muito com à fazer tem esse ela as mais meu ao minha vocês são tenho pai aqui foi estou
            era há sou bem esta estava como seu acho quer estão ainda nós eles sua todo tudo meus sei ser mãe
            obrigado olha só já vou quem pode disse onde dos quando nos sempre lhe quero todos coisa dele nunca nada
            vem teu essa ninguém algo mas posso agora isto ter dizer até dinheiro tua cara matar morto né vale favor
            bom precisa preciso noite mal mesmo alguém às aos casa também homem carro senhor hoje pela nas vamos lá
            manhã porque tão porta fazendo nossa mim queria sobre antes gosto num tempo melhor nosso vida pelo fez
            comigo seus desde sabe pessoas tinha falar vos gosta amor deveria amanhã gostaria trabalho três ficar
            amigo faz ver dela ontem gente vá eram então assim quanto sai alguma aconteceu novo anos têm ajuda elas
            certeza passa qual lugar tarde cuidado coisas dias pouco ficou sol poderia contigo rapaz vezes mundo
            disso água parece hora verdade entre muitos estar devo comprar problema somos muitas certo dois sabia
            foram fica quase sozinho quarto seja depois sim comer cadê chega desculpe garoto numa obrigada puxa
            querida deixa boa durante semana aquilo mora será pessoa deu deve irmão trabalhar consigo crianças
            estavam temos menos filho senhora estamos passar feliz grande guerra ler neste diz sair aquele mulher
            horas terra espero nenhum minhas vão realmente língua medo música acha fala livros filhos quantos
            primeiro amigos algumas começou dá saber suas morte médico nova todas volta irmã carta difícil faça fui
            palavras comprou história jogo estado deixe demais nome tenha teve velho ajudar estudar cidade havia
            apenas longe polícia calma digo droga duas querido ideia fosse encontrar mesa partir muita"],
        'GL' => [WritingSystem::Latin, 0.34, "a e da o non de que se el no na é eu en este á unha vai me do un máis
            os para ti está por co ben con ela as miña bo teño meu ao cando son súa sen pai ten foi estou era moi
            can esta ano como túa seu facer mañá nós eles podo quen uns hoxe pola todo ata hai coa mellor meus sei
            ser grazas nai só vou pode aquí pero onde dos nos sempre xente quero todos polo xa ninguén ás nunca nada
            teu algo agora isto ter dicir ó lle nun cara mamá mor oh papá vale están onte ese favor esa nosa home
            preciso moito noite mal mesmo estás creo neno aos iso casa mans coche cartos despois nunha nas vas vamos
            dun dunha fixo noso queres podes porque dixo muller tamén porta estaba nin sobre alguén antes así tan
            traballo aínda quere tempo tes vida coma pelo día axuda cunha comigo seus desde sabe moitas coidado
            dende pasou falar teus dous moitos tiña amor amigo ver sabes podería ven dúas irmán alí imos unhas
            aconteceu auga canto erros escola nenos facendo novo cada tres anos malo elas cousas ollos lugar tarde
            fai gustaríame súas pouco sol contigo rapaz diñeiro facelo fillo mundo parece había hora verdade
            demasiado entre gran irmá persoas estar axiña dixen foron rapaza problema somos certo vivo fermosa
            ningunha persoa vostede comer abonda cun dixeches entón fixen lles síntoo tampouco vaite veña xunto ceo
            deixa boa corazón durante semana será branco comezou cres gústame realidade vén policía deu temos días
            menos estamos feliz grande aniversario calquera cousa estraño mentres saíu soño vello árbore frío guerra
            ler neste pasa mira horas terra espero quería historia medo música fala amigos cal algunha alumnos
            durmir fillos francés lonxe miñas teñen dá saber morte médico nova teléfono todas veces vivir cea volta
            carta difícil estado demais nome estudar cidade"],
        'CA' => [WritingSystem::Latin, 0.44, "i a la es de he li que el no dir és en si em al un va ha els et les
            van per amb una ho hi ell vaig mai com més què ja molt està aquest això meu ella té aquesta jo del són
            tinc vull qui meva has bon fer als seva era sí puc sou estava hem seu estic cosa quan ens tot pot meus
            ser déu gràcies sisplau sóc noi teva aquí dos ets sempre cotxe ningú res només perquè però us bé teu
            gent ara vols diners sense cara hola mare matar merda mort oh pare nit anar favor allò home ells fa mal
            amic veure matí casa estan encara nosaltres cap també vas fet avui dels alguna heu necessito sap porta
            pel pots sobre tan anys mateix passat parlar fins vida m'agrada tots temps algú prou tens massa menjar
            tant seus anem quina teus vos llum nen crec molts abans millor allà senyor estat soc tenim tornar
            veritat cel després l'escola bona cada tres arribar poc sembla tothom ajuda fent agrada coses demà
            setmana trobar passa començar estàs m'agradaria moltes perdre vist dic ahir aquell fill fàcil haver
            llegir m'ha s'ha tenir sol quin amics cinc set hora entre gran món dues sigui sovint vegada viure estar
            volem vosaltres comprar problema aviat ciutat hauria l'home pares tenia ulls vostè vol sabia aigua cop
            feina l'aigua marxar saps serà aixo aleshores doncs esclar nois perdó vinga deixa fan parla d'un dies
            deu així bisexual dona donar l'any mica peix posar ràpid sentir sols t'ho truca'm trucar diu passar
            anglès cafè d'anar història m'he minuts nens paraula persones totes guerra tard mira espero agraden
            algun faré gaire germà jove l'amor lícula pluja prop riu telèfon tota turc vegades música policia cal
            persona venir saber nova carta difícil prendre ajudar gens havia morir petit vostra aquella mentre val
            fort anat nom nostra d' l'"],
        'FR' => [WritingSystem::Latin, 0.45, "te a je la on est sa ma il de que se vous ne du en pas le y tu si dit
            là me nous un va une elle et les ce au c'est j'ai pour ai mes dans suis par ils à as plus ça sont faire
            avec des mon fait mais cette son lui n'est qui qu'il ont elles bon était moi tout veux très avez
            pourquoi toi été être sur cela où êtes comment ton ici rien hier comme peut jamais dieu désolé maman
            merde monsieur ouais putain tuer quand sais n'ai toujours encore chose nos bien avons leur besoin même
            personne peu faut vais sommes ses s'il ces mort né oh aujourd'hui voiture aussi quoi aux mal fais
            qu'elle dire cet votre s'est peux avoir porte qu'est vas beaucoup j'étais n'a tous nuit passé m'a maison
            quelqu'un t qu'on deux dis tes pense temps crois assez matin voulez voir monde trop quelque vraiment
            allez merci avait vos notre aller eux sans allons laisse maintenant ami déjà parler travail n'y homme
            enfants l'a alors fois mère veut père combien quelle sûr vont grand vers plaît viens demain pris chez
            jour après donc trois t'es lit toute bonne mieux soit parle oui d'une depuis c'était juste aide l'ai
            quel sait manger femme heures entre l'air passe vie soir jours toutes doit police ans avant j'aime mot
            dois l'école pouvez aime fille d'accord pays argent arrête attendez attends c' calme chéri chérie gamin
            gars j' madame qu' souvent t'as venez voilà dû d'un acheté sous d'être belle j'aimerais chaque autre
            ceci fut langue rester écrit grande problème tard l'eau leurs puis choses nouveau trouvé chambre savoir
            mangé raison donné pendant pu qu'ils amis frère venu étaient l'argent venir quelques vérité nouvelle
            semble longtemps n'ont fils heureux contre n'as devrais prendre gens seul petit peur fort vite nom d'
            fini l' parents rapport partir sois bas beau pensé"],
        'IT' => [WritingSystem::Latin, 0.38, "i a e da la mi il è che non di in le tu si sono vai me al un va io ha
            per una ho ti lo so mai lei chi con questo dei loro molto perché fare detto mia più suo lui del mio qui
            essere questa dove gli andiamo era vado hanno ancora ci cosa fatto voi tutto della voglio come sua
            abbiamo hai sei tutti stato cazzo grazie papà ragazzi scusa signore quello sta delle noi siamo alla nel
            tuo disse vuole quando c'è sempre può bisogno nella posso vero sia andare tua anche mamma merda morto né
            pane vale soldi adesso ora solo andate piace avete fa quella qualcuno nessuno vanno dire niente sto bene
            qualcosa così penso casa amico cose vuoi siete lavoro lì sul puoi avere già macchina porta oggi stanno
            qua tempo suoi nulla degli nostro successo troppo uno parlare sulla farlo notte due ero domani davvero
            aveva scuola voleva favore sembra piacere gente stata giorno sue stai ogni quanto ragazzo sai visto
            aiuto facendo sarà vostro qual lavorare dalla prima mangiare mattina fai miei l'ha l'ho vogliamo lingua
            letto veramente nuovo felice vorrei vedere tra andato meglio senza studiare zie quel uomo imparare
            cercare stava padre comprato devo state nuova spesso amo riesco sì migliore tuoi problema certo paura
            caffè settimana sicuro allora qualche ciò piacciono ieri accidenti aspetta bambino capito dell' dispiace
            lascia poi scusi uccidere un' dal parla mangiato altro vostri persone dice dopo sarebbe deve male dato
            molti città chiesto presto tutte dovuto prendere madre preso volete comprare grande modo appena dovrebbe
            fuori possiamo aiutare sola questi pensavo vita lettera queste perso devi visitato dobbiamo stanza
            proprio persona cibo passaporto birra potrebbe sentito volte avuto morte volta genitori trovato dai
            ragazza mele nome finito fu moglie amiche volevo cui spero vostra amici mentre problemi anni nostra
            basta calma dico l' polizia tesoro vieni basi meno fosse"],
        'RO' => [WritingSystem::Latin, 0.33, "te i a e la să mi l o ar de se nu el în ne ei eu este că cu un va am
            ce asta sunt pentru au pe fost ai din mă mai s are care meu foarte lui cum ea îmi dar când acest fi mea
            spus era această dacă bine m făcut face vă poate unde vreau voi tot ştiu acum nevoie pot cine trebuie
            domnule dumnezeu mamă mulţumesc naiba tată ceva noi îi aici despre spune încă vrea niciodată într doar
            nimic fel după nici fără toate mult ca place mama mare mort pare tău fac cred îl ora sau ţi mine acolo
            vrei cineva avem toţi multe aşa rău suntem lucru oameni până bani maşina timp venit mereu rog trebui
            prea nimeni său decât tine sigur cât aş telefon vor trei ăsta fie putea mergem acasă bun ştie atât chiar
            facă văzut nostru mâine veni avea avut timpul aţi bună ceea acesta lasă aceasta fiecare eram lor există
            sub stai toată cel astăzi ani faci întâmplat două aia ajutor ştii înainte prima totul mulţi copil
            noastră viaţa vorbesc cumpărat tatăl îşi noapte dumneavoastră luat şcoală loc merge singur zi vorbeşte
            crezi maşină putut scuze aceste casă fiu problema lumea mei aşteaptă prieten dintre merg ori început
            ieri frumoasă oamenii peste uitat văd deja ajunge atunci băiat băieţi copiii dimineaţă drace eşti fii
            haide iubito omoare pleacă poliţia scris sînt uşa vrem zis îţi ăla şi auzit câte sunteţi întotdeauna
            tale afară cauza doi nişte pierdut câteva destul probabil erau găsit vorbeşti adevărat plecat spui spun
            ziua vei aproape azi curând prin nouă repede trecut fericit apă arată duc dă plouă puteţi vrut câinele
            dată departe luni simt trebuit împreună măcar putem târziu unul încercat masă murit cea acord engleză
            imediat mers orice plac adevărul vom dau dai probleme dus mele calm calma egal rost gol beau dormit pune
            alte marea"],
        'PL' => [WritingSystem::Latin, 0.19, "i on nie mi ma się o to jest po na w tu ta że do go czy z ze co mnie
            ja tego za jestem jak są bardzo był od tym już jego jesteś ten ona mogę moja nad dla kiedy mój mam może
            tylko chcę było tak ci nigdy oni być cię by jeszcze pan proszę im będzie gdzie coś dlaczego przez kto
            masz była wiem boże cholera dziękuję kurwa przepraszam zabić dobrze sobie zawsze aby tam wszystko żeby
            powiedział mu jej ale nic muszę ile ją wszyscy jeśli chcesz moje ty tutaj mama mamo dom samochód musisz
            nikt teraz domu właśnie jesteśmy mamy twój ktoś bez musimy zrobić nas gdy ludzie też pieniądze drzwi
            siebie rzeczy dużo mną niż twoja mają potrzebuję telefon możesz stało iść naprawdę ciebie dziecko lubię
            mówi chciałbym wczoraj dziś więcej pod powiedz więc tę byłem myślę przy wiele miał lubi czasu dzieci
            prawda trzy chyba czas trochę tej zbyt pomoc rano ojciec pani przed moim pracy został dzisiaj dzień
            swoje często robić ani żebyś tobą będę powiedzieć lepiej chce nam życie pieniędzy swój dwa nim szybko
            wygląda ludzi czego jutro noc pomóc swoją zrobił który niego mojego powinieneś wiesz możemy czemu idę
            widziałem problem jaki lat prawie dobry kiedyś musi mieszka mówić chciał swojego mógł pracę zobaczyć
            robisz minut cały wszystkie kilka nawet twoje robi można zostać bóg chodź choć chłopak czekaj dosyć
            facet gówno jasne kochanie martwy policja pomóż przyjaciel przykro roku spokojnie wy zostaw każdy długo
            razem powodu prostu nadzieję temu moją swojej miałem myślisz stanie będziesz lata wciąż wcześniej wielu
            myślałem nowy wieczorem nich taki kupić nią podoba wiedzieć nocy twoim swoim raz spać wszystkich uczyć
            wcześnie jakie zdanie książki poszedł wody jeść angielsku które człowiek tomek byli lubisz przyjdzie
            razy wydaje bardziej przyszedł dni kocham angielskiego końcu trzeba mleko celu droga gra hej warte mojej
            list rozumiem pana ranka"],
        'CS' => [WritingSystem::Latin, 0.19, "a je mi o to jsem se na tu si do že v z jsi ho ti co mě byl ve s za
            jak jsme má jsou proč od řekl už ten ještě mám ona jste tady můj být když kde ano tě velmi tohle tak
            něco by chci kdo pro byla teď nikdo bože děkuju promiň sakra zabít k aby tam já bylo moc mu není dělat
            ale všechno nikdy nic bude jako máš prosím dobře toto kdy všichni jí jeho vás moje lidé měl bych ses
            jestli ty nás nebo jen peníze vím budu někdo myslím svého tvůj rád bez můžeš auto své udělat mít dost
            udělal víc máme vždy mají dítě vždycky dveře hodně chceš dnes protože než musím otec každý možná chtěl
            telefon bys jít věci řekni čas musíš kolik při práci můžu stalo před pod děti také jim určitě musíme
            máte vám mohl tři dlouho nechci práce viděl zítra abych tvoje víš ráno mnou pomoc nevím vážně toho neměl
            tím opravdu včera nebyl jenom svůj příliš svoje pravdu ven měli mluvit věděl říct ani všechny domů
            nejsem tebe může vy nám dům její vůbec líbí koupil chce kdybych nemám brzy tato sebe asi ráda nemá tento
            které noc let nemůžu jednu vědět někdy sám pořád nemohu děláš lidi svoji více až dva nemohl člověk který
            raději přišel lidí doma byste potřebuji dobrý nechtěl stále musí mnoho právě život dělá šel mluvím týden
            vidět myslíš abys doufám nebudu jdu bůh díky děkuji jasně jich klid kluk mrtvý máma ně něho omlouvám
            paní pojď policie potřebuju počkej přítel taky táta řeka říká dal rychle žádné zapomněl pokud vypadá
            mluví něj poslední pomoct můžete nevěděl potřebuje tenhle řekla nemůže pracovat tomu jejich často jíst
            kéž svým kdyby nějaké této nich obvykle měla slovo ať kvůli námi dopis jaké oči voda žena žije dá trochu
            nechce tebou byli nebude večer dobré budeš myslel jasné šla šli dostal"],
        'SK' => [WritingSystem::Latin, 0.23, "a je nie mi sa ma o to po na som tu si do čo že v ako z sú ho ti so ak
            s ja za prečo ju ste veľmi sme má od bol už všetko ten mám ona ťa môj moja kde tak chcem by ešte im
            dobre tie kto bola niečo prepáč zabiť ďakujem byť k aby tam bolo mu jej ale nikdy bude kedy keď máš
            prosím toto len jeho pre vás tvoj nič vo moje všetci viem povedal alebo svoj vieš ty sama nás mama pane
            dom svoju môžem majú teraz mal dvere myslím áno ľudia nikto povedz rád bez auto koľko robiť viac môžeš
            veľa máme vždy ísť peniaze neviem chceš mať dnes zajtra než musím otec každý aké deň urobiť ide hovorí
            čas musíš aj rada mala naozaj stalo pod také musíme máte vám môžeme niekedy tiež tvoja možno nemôžem
            táto viete mňa urobil chyba tvoje ráno mnou pomoc toho hovoríš teba potrebujem povedať veci dve budem
            včera dlho dosť svoje aký chcel pravdu hovoriť milujem niekto príliš ani vy svet nám hovoríte pomôcť
            však určite chce páči nemám ktorý kúpil všetky dieťa keby svojho sebe radi povedala asi priateľ vážne
            nemá tento domov človek noc sám videla boli neho tri idem aká hovorím odpoveď videl až deti túto dva nej
            vie doma seba môže či dobrý stále ktoré vedieť vyzerá musí robíš život nebol vôbec myslíš boh mŕtvy
            nechaj počkaj poď pretože zlatko ľutujem dal istý nevie povie prišiel tieto jem tomu nechcem nehovorím
            tým volá znova šiel školy často iba nich akú lepšie povedzte všetkých slovo naučiť oči voda žena raz
            dúfam môžete poriadku práve príde robí svete svojej žije hovoria taký týždeň úplne dá trochu nechce
            chcela chlieb dobrú mačky napísal pondelok poznáš prácu vidieť vonku tebou nebude večer jesť dobré budeš
            myslel jasné prišla telo šla dostal polícia hej okej mojej list rozumiem leto osem sedem vedel"],
        'HU' => [WritingSystem::Latin, 0.23, "te a nem mi is ki de ez el az ne hogy egy és sem ha van volt meg már
            ezt még én kell csak be vagyok azt vagy mit nagyon itt nekem mint miért most nincs ő jó minden mindig
            neked úgy tudom olyan amit sok jól lesz hol volna bocs gyerünk istenem köszönöm megölni sajnálom uram
            lehet mikor vannak valami soha ott engem fel tudod ilyen akarok semmi tudok senki ember neki vagyunk
            vele aki így mert lenne elég kellene akkor hogyan rá akarom mondta velem téged történt akarsz vissza
            valaki veled igen pénzt őt mondd milyen emberek kérem két új nagy ide túl semmit fog mindent nap azért
            menj gyere egész reggel dolog amikor voltam valamit kellett talán majd ők három holnap pénz szeretem
            mindenki ami szép tegnap isten tudja ön sokat több oda ezért hagyd láttam kis szeretnék barátom éjjel
            tudsz egyedül ebben kicsit tudtam biztos kérlek akar ezek gyerek teljesen után fiú nekünk előtt velünk
            fogok otthon csinálni benne lenni tetszik erre őket magam nehéz tud hiszem melyik menni megint ennek
            jobban igaz áll rám egyszer rossz át beszélni nélkül hát magát mennyi mondani alatt idő hány gyakran
            szereti szerintem tűnik beszél megy első csinálsz tudni ajtó anya bocsánat drágám fenébe fiúk francba
            halott jössz kocsi nyugi persze rendben rendőrség segíts segítség szar szia várj magad együtt néhány fél
            róla segíteni apám megyek mondtam inkább miatt gyorsan minket legjobb szeretném jön tenni ezen ezzel
            hozzá legyen légy sosem tovább saját jött voltak egyik fogom ugye lett többet tényleg voltál éppen
            akartam nő jobb dolgozik remélem annyira aztán hadd igazán másik erről férfi lány értem ahogy egyáltalán
            haza venni egyet hosszú gyerekek nektek szabad vettem össze hanem vagytok kávét látni régi vett jönni
            hamar ajtót eső hallottam fontos levelet mintha szeret óra dolgozni enni innen szükségem bal oké maga
            mire tart bele tele hét ban"],
        'FI' => [WritingSystem::Latin, 0.10, "on he se hän ei en me minä että et mitä sinä ole tämä minun oli ja
            kuin olen hänen sinun ovat niin onko olet minua jo sitä sen ollut kaikki vain kun nyt koskaan miksi
            hyvin täällä sinua meni mitään kanssa mutta voi miten siitä hyvä mikä oletko haluan jos täytyy pitää
            vielä häntä missä anteeksi helvetti hitto isä jumala kiitos tappaa äiti meidän olla tässä tuo tätä
            minulla minulle jotain kuka olemme mä älä sanoi paljon aina mies todella tehdä kuinka ennen rahaa tiedän
            kukaan siellä sitten iso milloin tee eikö auto tämän olin teidän saa siinä kyllä olisi joka tästä ilman
            mennä sinulla tänään sinulle voin olette vaan nimeni voit jälkeen vähän tapahtui tule myös pitäisi juuri
            haluatko ihmiset tulee sä tiedä mun kolme poika tarvitsen liian enää puhua hänellä joku hänet tietää
            meitä halua osaa pidä eilen eivät mene koko kaksi heidän emme pidän kotiin minusta hyvää hänelle teen
            yksi takaisin ikinä ihan voisitko aikaa meillä saat huomenna ehkä ota näin pois tuota tänä mistä teet
            tuon sai lapsi näyttää viime teitä tiedät aika enemmän ettei asia heitä noin ulos oliko olevan apua
            syödä usein auttaa siihen tosi haluaa haluaisin koska nämä teki vuotta yksin sinut rakastan haluat
            nähnyt päivä aivan mihin olivat voinut varma usko kuollut kerran syö yhtä monta tykkää kiinni töitä ajan
            juo kaiken muuta minut vuonna luulen kertoa tehnyt vanha tuli etkö pitänyt sanoa taas kertaa anna
            aamulla asiat jätä kanssani kaveri kulta mennään odota pahoillani poliisi rauhassa riittää selvä
            tarkoitat ystävä yö yöllä oikein itse puhuu tiennyt tänne asuu ongelma kello tähän yhtään tulla pian
            voinko tekee totta tykkään kaunis yli puhu tiedätkö jotakin nopeasti mieltä kauan luulin alkoi meille
            ostaa suuri täysin sillä toivon halusi heti isäni tällä kallis saada englantia lähteä parempi alkaa
            kotona menen yhä ymmärrä käynyt naimisiin tulen ovi autoa ette oo aja joo paska piti sano kirja näe
            kuningas maailma alas sinne muita juna"],
        'ET' => [WritingSystem::Latin, 0.17, "te on sa ma ei ta kas me see seda et ka kui ole su mulle minu oli ja
            ära olen kõik mida oled miks selle midagi sind tahan oma mind sulle tema siin mis hea kus sinu ema
            kuidas nii talle nad mul välja pole kes väga kunagi meie teda mitte ütles keegi aitäh härra jumal kurat
            tappa vabandust olnud tagasi vaja olla aga pean sellest mu veel nüüd tean ainult oleme või need koos
            lapsed seal end isa mina just palju millal teed teie taha hästi pane vale meeldib täna mine pead pärast
            tead kaua palun teha sina minna aita läks olid siis saan tee auto alati jah juba olete poiss sõber võib
            olin viskas saa kaks maja räägi tea ilma mees minuga peab saad sest tahad ütle sul nagu aega arvan ilus
            juhtus liiga peame tule aru minema telefon pea üle enne inimesed saanud kolm meil suur tahab valmis linn
            kodus läheb rääkida selles raha elab parem üles meid neid sellega sisse surnud oleks räägid tahtnud
            tegema must armastan eest elu naine räägin õppida teen hommikul laps oota tänan öö homme inimene isegi
            kiiresti meeldivad natuke peale rohkem üks pani eile sai aastat huvitav ikka meeldi praegu räägib teada
            tegi teil tuleb tööd koju enam lähme millest elada elan lihtne läbi lähen oskab ostis peaks päev saab
            tõesti viis üksi asi tere kuhu minust sinuga teadnud teeb temaga töötab uue vana väsinud õde õhtul last
            arst asub iga igal kogu kohvi näinud oleksin olema päeva raske süüa teab vanem väike ärge õpin vend tuli
            head aitab asjad anna jäta nemad noh politsei rahu teid uks vabanda vajan aidata arvad eelmisel haige
            ilm jaoks karda kindel kooli koolis kõige noor nägin näha osta piisavalt poleks polnud pool poola siia
            sööb teinud valge vihkan vihma võta õigus õlut tulla pere kallis saada tulen enda vett ette joo kirja
            näe taga maga ega halb ise kuningas maailma maha"],
        'SV' => [WritingSystem::Latin, 0.35, "i jag är inte att de min nu det som vi ni du har en man han på här ha
            för den till var om vad ett mig hon med din kan av hur och sin dig så mycket göra måste ska vill kommer
            honom där dag hade ut behöver dem bil skulle när varför kom hem tre oss än vet blev gör någon från sig
            vara bara död döda förlåt jävla tack något gå alla henne lite borde ingen bra upp kunde vem tror fel
            mina aldrig ville mitt bli mer tycker far herr mamma mor pappa såg får hjälpa gott blir vilken allt
            efter ned sina alltid inget låt själv tar gjorde då gillar finns dina säger hans också sade sitt
            ingenting dörren ditt hjälp illa går varit gjort igen gick barn detta älskar fick många vänta två
            väldigt gav morgon pengar kanske vän känner över verkligen under komma utan sluta folk vore fortfarande
            åt år tog bilen vid vilja äter pratar tala kunna någonting denna tillbaka hände saker äta köpte få hela
            deras innan vår talar eller säg varje några säga hemma redan håller ledsen ge spelar hus länge rätt
            gammal namn åka glad spela gång nästan hennes idag problem nej sett bättre sedan stanna tid klockan
            längre vårt förstår mot fråga hoppas nya köpa kände ligger följ grabben kille lugn nåt polisen räcker
            sak skit sån tyvärr älskling vänner människor ner sådan bort snäll väg andra trodde bror lång natt ensam
            någonsin rädd hittade tänker prata livet kväll lära svårt ofta inga helt riktigt precis jobb försökte
            rum säker stor arbetar händer vatten sagt satt dricker nästa slut heter visste land gamla rummet sant
            står berätta började emot trött slå klar ny första lämna titta vilket enda fru gånger igår imorgon val
            läsa lätt tillsammans vägen fort verkar direkt fram liv bilar dotter ger hatt hej klart lade morse okej
            rolig syster vete tiden"],
        'DA' => [WritingSystem::Latin, 0.37, "i er jeg de min det at som vi ikke du har en han men på til der den et
            og var om os for mig ham med din hun op hvad kan af sin have her dig vil ved mit meget så hvor kommer
            dag kun havde dem bil skulle noget kom må tre ud skal tak blev være alle sig hende dræbe fanden undskyld
            dette hvorfor fra gøre over gå disse når sagde godt lad penge ingen vores gik hvem tror lige bare bliver
            end aldrig ville kunne hver alt gør nogen død far hr mor okay altid får hvordan mere mine efter lide
            mand denne tur ned blive siger nogle børn hvis blevet morgen gjorde selv før hans været tilbage mange
            uden sine lidt går nok gjort fik igen væk barn hjælpe dine intet sit hjem deres telefon måtte taler gav
            tager også jer burde jeres under komme hendes folk år tog hjælp bilen tage synes ind kender ting ven få
            hvornår sad bange eller elsker hvilken ønsker købt god arbejde måske gang hele hen vand døren sidste
            vidste endnu lille købte hus let spiser set behøver problem nej købe navn siden skete mennesker tid
            gerne huset seng spise bør længere stadig byen ligger bliv dreng lort skat arbejder tale ret sådan smuk
            ofte virkelig alene bror gange andre bedre give uge lærer fandt vær hjemme drikker søn troede livet
            anden nogensinde helt sammen fejl hinanden kvinde lave sandt hunde laver spørgsmål hader håber næsten
            vej politiet sandheden ønskede stor begyndte fået lavet træt langt sagt hedder længe mælk allerede
            gammel klokken dage taget æg holder land forældre læge venner bedste kæreste æble står værelse giv gået
            aften cykel pige vejen fortalte klar ny kvinder kører døde første hurtigt sidder øjne nye verden fuld
            forstår sige tidligt nat liv baby beklager fyr følg hej klart lade rolig tit lærte gave hold kone lære
            spille tiden"],
        'NB' => [WritingSystem::Latin, 0.39, "i er jeg de min det at som vi ikke du har en han men på ha til der den
            et og var om for hva meg ham med din hun kan å av deg sin her vil så noe hvor gjøre kommer ble dag ut
            seg dem skulle noen nå kom mye må tre skal dere trenger veldig oss vet hadde gjør være alle vært ser gud
            dette hvorfor fra sta over gå disse henne når aldri godt opp gutt ingen bra hvem tror enn bare liker
            ville kunne mitt hver bli alt mer nei fikk gikk drepe død faen hell herr mamma mor pappa takk unnskyld
            uten får hvordan sier blir mine penger etter denne igjen ned litt alltid hvis morgen hjelpe tar gjorde
            selv før hans været mange sitt ingenting sine ditt går nok tok gjort barn dine hjem deres gi måtte
            snakker vis mann også burde tilbake dra under snakke komme venn folk år blitt lyst bilen inn synes
            ganger fant ting fortsatt mens få vår ønske eller gal elsker hvilken ønsker hjelp kanskje god gang hele
            felles finne dro døren jobber skjedde spiser hater glad vondt hennes problem passe siste sett siden
            mennesker tid vårt huset feil mot spise faren bør kjøpe ligger kjære kjøpte bort ofte virkelig lange
            alene lenge trodde bror andre bedre lærer rommet natt nesten vær vei veien hjemme neste drikker livet
            snakket vanskelig helt sammen lett kjenner gitt fortelle leser moren tatt tenker uke politiet jobb stor
            lag langt sagt satt allerede gammel barna ennå klokken heter visste holder land venner lenger sant står
            broren foreldrene jobben opptatt tidlig ganske døra mellom slå ferdig fortalte klar ny drar hverandre
            studere enda døde første nye verden fort dager finnes lage sannheten trengte vant forstår snill vite
            kveld rett liv bak beklager dritt fyr følg hallo hatt klart sånn sånt lærte gave hold kone spille tiden
            greit hatten"],
        'IS' => [WritingSystem::Latin, 0.35, "að ég er ekki í það þú en á hann hún sem við til um þetta og mér var
            með fyrir mig hvað þér af vil eru minn honum þig svo mjög hefur vera þau dag fer hef hvar mín þessi
            þegar kom okkar skal ekkert hafa hvernig verið getur okkur fara vel þið bara fór eftir dauður fjandinn
            fyrirgefðu guð pabbi get já veit verður út frá þess henni hér aldrei þinn upp því enn ertu aftur alltaf
            koma þarf enginn dyrnar þín mitt hver nei þessu sama drepa hr mamma né takk hverju hjálp þitt gott einn
            sagði þeir allt maður morgun áður heim hana eins allir hafði hvers þá sér voru hérna núna verðum þær
            vinsamlegast varð ykkur svona eitthvað hans sitt illa gær gera ert fólk segja klukkan mikið tíma líka
            þar þarft farðu geta þeirra erum nú hjá hversu meira mun gerir gerðu höfum væri þeim saman eða segðu
            verð vilt hennar ættir vegna yfir komdu segir vinur utan langar ef nema smá hvort undir án ykkar fá ætti
            drekka vilja hata heima held tala inn verða geturðu hvenær sínum þessa úr býr tók gæti sinni viltu átt
            kemur fleiri afsakið peninga húsið talar gert hefurðu hvaða hvert finnst bíllinn nótt rétt hjálpa búinn
            kaupa mínum nóg strákur sá borða vildi öll gaman hugsa margar þessum þína mína sjá tíu eina einhver
            heldur læra fengið fimm gerði keypti áfram taka komið líkar lítur mundi séð engin föður góð lengi mátt
            nokkuð þreytt oft andskotinn auðvitað bíddu dáinn elskan gerðist halló hlutir kannski krakki láttu
            lögreglan peningar rólegur daga ennþá fyrst hverjum loksins tungumál ára góður gamall gat hægt kominn
            lengur maðurinn nærri þarna þennan minni hratt mánuði skiptir vinnuna ætla elska vita barnið bróðir
            burtu daginn eruð farið hefðir hjálpað hlakka hugmynd leið láta nota lag langt sagt niður satt ár einu
            annað lesa fram allan allar annar betri fyrr fær ganga komin"],
        'DE' => [WritingSystem::Latin, 0.35, "ich an er es ist die sie nicht das du dir in man zu ein der um den wir
            was mir habe und ihr auf eine sich hat mich so haben ja von einen für mit dass hast wie des noch sein
            sind war dich kann sehr wird wenn meine oder schon als mein dem etwas bin immer warum bist werden keine
            weiß ihn aus euch will bitte gut ihm uns im nach nichts gehen seine hier alle auch wo aber sei können
            danke entschuldigung scheiße töten verdammt einem wer ihre machen über kein gibt nur jetzt deine einer
            geht sagte wirklich kannst alt alles helfen müssen muss doch bei wieder hell okay dein hätte gerade mehr
            mal meinen wäre willst wollen morgen diese viel ab tun heute niemand waren dieses ganz zum mag daß werde
            wurde seid viele wann tut sagen hatte dieser gesagt denn lass möchte sollte vor jemand besser deinen
            würde habt passiert vielleicht sehen macht falsch komme wohl genug einmal wissen einfach essen gesehen
            zur glaube gemacht drei brauche sprechen wollte keinen kommt weil zwei lassen ohne gestern dann soll
            seinen leid nein ins dort gehört braucht ging musst diesen selbst lernen getan gar hin ihren diesem bis
            liebe sollen ob schnell kommen wirst jeder seit meiner gerne meinem geben könnte sicher sieht zurück
            konnte machst denke komm gute oft brauchst frau freund geh hilfe ihnen junge kinder leute polizei ruhig
            schatz vater durch warten kaufen seinem dies fahren lange gab sag bleiben gekauft sah seiner allein
            vergessen zusammen gern recht schön unsere davon hoffe weißt spricht neue gegangen hören spielen steht
            unter gekommen kennen lesen gefällt darf wahr darüber scheint solltest sagt dachte liegt glauben unser
            gefunden ganze ganzen gleich vom bekommen finden gefallen eines gehe tat gegen glücklich brauchen lieber
            früher kenne klar gewesen also egal hallo hätten warte damit beim halb sollten daran hatten alte allem
            bekannt"],
        'NL' => [WritingSystem::Latin, 0.41, "te je ik er is het die een de niet in en zijn hij u dit dat zo me dan
            al heb heeft ons mijn was van om of ze voor hun wat naar op ben kan we gaan wil hebben met jullie wie
            moet aan deze zal zou geen mij haar weet doen dag kun hoe als zij kom hem uit waar nog had bent maar
            daar tot ga kunnen jij moeten hier hou hebt waarom bij denk bedankt doden meneer verdomme gaat erg zei
            goed veel over heel niets altijd echt wanneer wel wij mensen iets nodig nooit laat alles dood sorry huis
            jouw gedaan willen onze deur helpen niks doet zeggen door ook werk alleen moe geld morgen bus
            alsjeblieft terug weer auto kon niemand waren mag weg uw toch zich vader tijd zeg wilt iemand misschien
            werd laten eet meer zien eten worden vis gewoon gezegd vind vandaag moest wordt leven eens komen tegen
            komt maken water blij genoeg houdt stop vriend vroeg kinderen gebeurd iedereen dingen jongen kunt doe
            gezien zit staat geef zeker wist woon zouden uur school toen graag kwam nieuwe weten jaar thuis leuk
            spijt spreken even gisteren zullen hele hen wacht moeder leren zonder wilde goede vrouw broer onder snel
            ging elkaar twee gekocht ooit nacht deed ge beter neem ziet praten zin drie dacht zie kopen allemaal zag
            zegt alstublieft houden vaak welke woont kind luister lijkt vol vrienden bijna geweest maakt hoeveel
            spreekt helemaal lezen dank duidelijk jezelf jongens mevrouw mezelf politie rustig schat zaak vinden
            beetje wachten bed haat lekker zitten één lange blijven gemaakt tien moeilijk nee geven koffie mee grote
            eerste gegaan gehad groot spreek werken vraag ligt kamer ouders gevonden nemen taal werkt kennen buiten
            spelen ziek brief elke gebruik gelukkig naam ontmoet probeer kijk land steeds keer dus dokter hulp
            tussen volgende hoop week baby bal erop hallo haten ie kies oké"],
        'TR' => [WritingSystem::Latin, 0.13, "mi o bu de bir ne en için çok var para değil kadar iyi ben bana ve onu
            her bunu onlar sana daha mı biz onun hiç benim şey neden sen beni sadece senin yok ona nasıl kim gibi
            siz istiyorum musun önce misin gün lütfen şimdi anne efendim lanet tanrım teşekkürler öldürmek üzgünüm
            burada tam zaman mu yardım ile gece seni söyledi biliyorum nerede olduğunu artık bize değilim gerçekten
            sizin vardı olmak kimse baba öldü olacak biliyor ama şeyi sonra hakkında dedi şu etti bunun bizim kötü
            oldu biraz buraya yoktu zaten araba hep iki sizi yapmak söyle çocuk asla orada fazla zorunda hiçbir
            belki büyük olarak oraya biri bile sanırım hasta telefon hâlâ benimle bütün kız size başka söyledim olan
            olur dün eğer izin adam güzel bizi üç gitmek yarın istiyor onunla eve birlikte evet görünüyor hangi
            fikir aldı insanlar etmek sabah tekrar bugün hafta hata sık yemek gerekiyor ver mü gitti çocuklar yalnız
            yaptı değildi ediyorum saat muhtemelen ziyaret yeni yıl aynı oldukça oda herkes satın bay mutlu
            arkadaşım kendi birkaç gerek hadi erkek olmadığını seninle geri geç teşekkür tek istemiyorum değilsin
            tüm fakat düşünüyor herhangi kez miyim neredeyse düşünüyorum polis akşam emin gerektiğini birçok
            olabilir kabul istedi karar küçük işte özür henüz kaç bazı verdim hayır şekilde geçen olacağını yapmayı
            uzun ediyor nedir evde kişi söylüyor böyle değildir işe içinde ister bilmiyorum istiyorsun olsun merak
            sanmıyorum onların mısın verdi istediğini nefret yemeği bırak devam almak bira yalan erken yaptığını git
            karşı yapmaya onları kendini allah doğru lazım sence ederim seviyorum ihtiyacım bekle bey dilerim
            gidelim hanım kahretsin kaldı kapı neler niye peki sakin tabii tatlım yap yapıyorsun yeter çünkü şunu
            ilk bilir şeyler benden eminim yağmur geldi iş başına bence hızlı konuşmak yaptım yapıyor zorundayım
            buna gelecek tarafından eski fark önemli şarkı olduğumu sorun tane olma zor başladı haber yavaş onlara
            düşündüm olduğu gel insan yer aldım gördüm günü bak bal tamam sigara ise"],
        'ID' => [WritingSystem::Latin, 0.29, "saya aku tidak di dia yang ini itu kamu dan akan bisa ke apa untuk
            dengan ada boleh adalah kita kami harus apakah sudah sana pergi ingin orang tahu mereka dari hari mau
            lebih perlu rumah kepada kau sedang sangat anak mana lagi banyak sini tak jangan hal kalian pernah semua
            seorang air dua baik mobil melihat siapa tuan benar berbicara telah bukan dapat datang karena punya
            tentang dalam laki kemarin masih melakukan seperti sekarang saja uang kereta suka besok kapan berkata
            terjadi baru belum bagaimana malam bolehkah makan jika kalau sama tua ayah cara ibu maaf mati membunuh
            tuhan juga mengapa tolong pada selalu mungkin kenapa terlalu hanya pikir bisakah begitu pun sesuatu
            teman setiap oleh semalam lakukan tahun bahwa pria sekali berapa belajar daripada tinggal pagi mari kota
            butuh tapi bagus melakukannya satu mulai berada memiliki cukup kasih menjadi tidur lihat terlihat
            katakan sebuah bilang membeli kata muda memberitahu tiga pintu telepon terima seseorang waktu sebelum
            mengatakan polisi bekerja ayo bicara mendapatkan membuat pasti jadi nanti gak saat mahal lalu lama
            bermain sakit sendiri besar jalan membaca sekolah menemukan nggak sampai rumahku bersama masalah hidup
            salah kok adik balik atas kali enam mencoba situ dekat beberapa banget menunggu kembali minum berjalan
            hati sebentar bertemu dingin lain nama kantor diri tetapi atau bulan luar sepertinya pulang tiba meja
            menulis merasa nomor hampir tempat pesawat seharusnya cepat kecil selamat kamar padaku sepeda sepuluh
            dunia duduk meminta pukul sungai depan enggak kabar rusak biarkan hujan gunung siang barang ketika
            selama tangan bertanya keluar mendapat surat bagaimanapun bareng begini brengsek cuman dong gimana gitu
            gue nyokap oke tenang tentu udah ikan lahir pohon toko berhenti makanan tanpa sedikit akhir aneh
            denganmu enak kalimat menikah ruangan paling menit stasiun dulu sisi bagi saudara cinta perempuan
            setelah mencari minggu ayahku bodoh pertanyaan sendirian setuju masuk panas sering jauh mampu mengambil
            tadi senang cuma dokter sih laba aja kalo pensil motor abu kupu"],
        'MS' => [WritingSystem::Latin, 0.33, "saya awak tidak di dia yang ini itu kamu dan anda akan ke ia apa untuk
            dengan ada kan mahu boleh adalah kita kami apakah sudah sana pergi ingin orang tahu mereka dari hari
            lebih perlu rumah kepada kau sedang sangat kerana anak mana lagi bercakap nak banyak sini tak jangan
            adakah pernah semua seorang air dua baik melihat siapa benar sila telah bukan dapat datang buat bila
            tentang esok dalam masih melakukan seperti sekarang mesti saja duit kereta sahaja wang suka betul
            berkata baru belum bagaimana malam lelaki bolehkah makan jika kalau mempunyai sama tua rasa ayah cara
            ibu maaf mati membunuh tuhan juga mengapa tolong pada selalu mungkin kenapa terlalu bahawa perkara hanya
            berlaku ialah begitu masa pun sesuatu beliau beritahu cakap hendak teman setiap tiada oleh semalam
            lakukan tahun macam sekali nampak berapa belajar daripada tinggal pagi mari telefon tapi bagus
            melakukannya berbuat kanak satu berada bapa kawan nombor memiliki cukup kasih cuba kerja menjadi tidur
            lihat katakan sebuah membeli kata berjumpa budak memberitahu tiga pintu terima bilik merasakan benda
            fikir seseorang waktu sebelum mengatakan kelihatan mendengar sedemikian selepas semasa sesiapa bekerja
            emak membuat pasti pejabat jadi nanti apabila manakah mahal lalu lama bermain sakit mula sendiri besar
            jalan membaca sekolah nampaknya sejuk sepatutnya sampai bersama masalah hidup salah adik balik polis
            patut atas kali enam bandar terdapat beberapa menunggu biar dah kembali minum berjalan hati sebentar
            bertemu berenang faham khabar memandu lain nama diri tetapi atau bulan luar pulang tiba menulis merasa
            hampir tempat berjaya gembira kegemaran muka sentiasa cepat kecil selamat dunia duduk meminta pukul
            sungai depan biarkan hujan biji barang ketika selama tangan jom syarikat bertanya keluar mendapat surat
            berasa bilakah hadapan kapal kucing melawat pelajar sekiranya abang ayuh bagitahu bertenang celaka encik
            guna mahukah puan sekejap tengok bunga berhenti makanan tanpa sedikit paling dulu bagi saudara cinta
            perempuan setelah mencari minggu masuk panas sering jauh mampu mengambil tadi senang amat cuma"],
        'TL' => [WritingSystem::Latin, 0.50, "ang ng sa hindi po mga na at ni ko si ito may pa siya ako niya mo ka
            ba para ninyo gusto akong ay kung iyan iyon nga kita kong isang wala kami kayo alam lang kailangan lahat
            akin tayo namin siyang natin nila walang anak bakit ano gawin bahay nang nasa sino ngayon puwede kaya
            sila iyo dapat pong pero ayaw kang bata niyang kanya dito babae dahil paano baka mayroon isa sinabi mas
            pera huwag kahit araw kanyang ginawa lalaki niyo kotse mong bukas sabihin inyo sina tao saan rin talaga
            sabi bago bus naman umalis gabi ginagawa maraming marami kaibigan mag tatay kahapon pumunta ikaw doon
            nasaan bang kayong kasama ninyong maaari totoo kay tama pag nakita pagkatapos rito kaming anong loob
            noong lamang pulis bilang ilang itong habang nanay kumain sigurado tingin bagay kayang nag tayong
            tulungan kaysa puwedeng aking parang umaga nating kapatid nangyari mahal taong tubig ganoon mabuti
            mahilig sakit muna hanggang sasakyan tatlong mula magkano sarili buong trabaho oras puno buhay
            kailangang mukhang ibang naming roon salamat kumakain lugar kuwarto kapag taon tungkol kailan iyong
            pupunta tulong bagong gagawin nito silang buwan aaral pinto siguro magaling malaking mundo ngayong
            malaki sobrang gaano bumili palagi akala pangalan diyan maging kilala problema dalawang magandang makita
            gustong maganda gamit marunong sinong beses madalas nakatira linggo masaya ayoko bwisit diyos ganito
            ganyan halika hintay inay itay iwan meron pasensya patawad patay patayin putang pwede sandali sayo
            masyadong pagkain talagang sinasabi magsalita pang asawa masyado raw kitang malapit mukha nakikita
            dumating ilalim nilang binti maliit panahon iba babaeng kamay siyudad amin mahirap naiintindihan daw
            tingnan buhok pamilya batang ilog usap mabilis sulat aral atin gumagawa gumawa tabi takot kusina isip
            palaging kanilang dalawa kanila niyan salamin guro naging nakalimutan madaling ganda klase nagtatrabaho
            oo pumasok sige keyk alis basta droga kaha kasi labas tara yan yun damit taga musika alas mesa ulo sopas
            puso edad"],
        'VI' => [WritingSystem::Latin, 0.38, "tôi không có bạn đã ấy anh một ta của em là đi đó làm cô ở người chúng
            sẽ nói này đang thể cho được gì ai với đến phải mai muốn biết cái trong con rất nhà vào họ để nào đây nó
            mình điều khi những và lại hãy rồi thấy nhiều nghĩ sao hơn như cần thế xe đâu ông chưa thì ra cũng quá
            mua thật vì vậy hôm chuyện tiền nữa còn nay quan mọi thứ tin trên hay trước hai nghe thích mẹ trời bố
            chúa chết giết khốn lỗi tại xin bị ăn nếu việc giờ nhìn học về cùng yêu giúp vẫn xa tối cảm bé cả cửa
            ngày sáng đúng nhưng tất bao từ ngoài mà khác mày hiểu nên trai sau từng luôn chị gái năm bà sự thôi
            đừng tao thành sống đầu rằng bảo xảy công lúc ý ít lắm chỉ nước mỗi cậu gặp nhất lá đấy các đợi tốt
            chiếc già đàn bắt mới sinh đêm ơn chờ bằng lên nhỉ tự thời câu ngủ tới chơi bình chứ xem qua hỏi nhiên
            cách định đều lời cuộc hàng nhau đủ lần mất nhé cảnh gian theo hết tìm phòng bộ đồng mưa đọc tập đề trẻ
            trí gọi số mặt thực án đẹp động bản thông thư gia nhận uống sát chắc nhiêu đường điện thú cứ thường
            trường tuổi tên trả trở vui giáo khó vừa bay bây màu viết bí sai quả tình cuốn lớn vẻ nhanh trông tay đồ
            chẳng ô đau bỏ bữa giải hoàn lẽ tuần dưới thay đổi tháng toàn lòng tưởng nhớ quyết dùng trọng ảnh khỏi
            nhân sợ buổi chút vấn chạy giá lâu lý thêm thức tra báo bơi gần quốc đánh hành ngay rời món hát bên tín
            tui thi bán hét bò ban lò"],
        'HR' => [WritingSystem::Latin, 0.23, "te i je da on mi o to li se bi na ne sam u si me do ako kad ti su s
            što ja nije za ste gdje bio ili od moj nisam tko će ovo smo ona ima moja kako vrijeme mogu uvijek sve
            želim ovdje oni ću kada im ga još samo bih treba zašto imam iz vidio biti kvragu dobro možeš jučer prije
            bilo bila mu nešto jesi znam jako kao koji danas vrlo molim rekao tvoj može sada ništa taj svoj vidjeti
            neki sama ljudi hvala mama mati oh oprostite tata ubiti svoju već kući tamo svi htio dvije čovjek koliko
            trebao vrata netko bez auto nikad imaš dijete nitko zar ići mnogo sutra ćeš nas posao vas trebam ono
            trebalo nisi moram novac znaš djeca tako više njegov moramo telefon ide neću mislim svijetu trebamo
            trebaš želiš reći hajde moraš možda čini jer riječ pod živi ih koja ćemo nema volim doći učiniti otac
            mene joj nisu tvoja vremena kaže mogao nismo mjesto poslije uopće tvoje stvari imamo kuća majka jedan
            rano svoje ova bog cijeli lijepo sad sretan došao nego ovaj puno pomoć tebe nikada dana zove koju malo
            zbog tome nam otišao želi reci kupiti tebi točno sebe radi rekla nemam nemoj baš jutro prijatelj sva
            htjela ostati raditi sljedeći umrijeti znati želio imao jednu stvarno tri idem neke toga problem sigurno
            dva kupio pomoći sviđa doma hoću večeras liječnik napraviti učinio godine bili svaki žao put život
            godina dok koje voli cijelu htjeli negdje nigdje njezin njihov ondje oprosti razumijem smijem smiješ
            sranje svijet tjedan trebala vidjela vjeruj vjerujem čovječe željela živjeti dobar misliš možete njegova
            ovu govori mora pitati ujutro izgleda jeste nećeš bolje često upravo tada lako puta toliko vidim pasa
            radim glazbu lijepa nakon napravila otići rječnik stići budi govoriti hladno jesti neće oči sobu svojim
            voda pusti star stvar žena živim ove nadam nova francuski"],
        'SR' => [WritingSystem::Latin, 0.32, "te i je da on mi sa o to li se bi na ne sam u si me ali ako ti šta su
            što ja nije za ste bio ili od moj ovde nisam će ovo smo ona ima moja kako uvek mogu sve želim oni ću
            kada gde ga još samo bih treba zašto imam iz biti dođavola izvinite dobro možeš bilo bila mu nešto jesi
            znam bude jako kao koji danas vrlo molim rekao pre tvoj moje može sada ništa taj svoj vreme veoma želeo
            ljudi hvala mama svoju već kući tamo svi neko juče koliko sto trebao vrata video bez auto čovek nikad
            imaš zar mnogo sutra ćeš nas posao vas ono trebalo nisi moram novac niko znaš tako više njegov zna
            moramo mesto telefon ide neću mislim želiš hajde moraš možda pet čini verujem jer dođi pod živi ih koja
            ćemo deca srećan zaista hteo nema volim otac mene joj nisu tvoja vremena kaže mogao posle uopšte lepo
            nismo tvoje reč stvari imamo kuća majka jedan rano dve budem uradio mislio svoje dete nećemo sad došao
            nego ovaj puno pomoć tebe tek nikada svet dana koju malo ranije zbog tome nam otišao želi razumem reci
            sebe radi rekla siguran nemam nemoj brzo tačno uradi baš jutro prijatelj sva imao jednu stvarno videla
            nama tri idem neke toga problem sigurno dva kupio pomoći sviđa loše uradiš tim ideš hoću večeras
            problema dosta potpuno godine bili svaki žao put život godina ponovo ukusne voleo dok koje voli biste
            hiljada htela hteli izvini jesmo negde nigde niste noć pomozi sledeći smem smeš takođe umreti veruj
            čoveče želela ceo dobar misliš možete njegova ovu govori mora svetu trešnje izgleda jeste nećeš bolje
            često upravo tada lako puta toliko vidim vidi radim budi hladno jesti neće oči sobu svojim drago uradila
            star stvar žena živim ove nadam francuski ovi probleme budeš knjiga mleko piše celu hej iste mom
            policija"],
        'SL' => [WritingSystem::Latin, 0.28, "te je da mi to ki se bi po na ne ni in si ta me ali dan sem že v z
            zelo ti so jaz lahko govoriš kaj s govorite kam za bo ste zakaj pri od vse jo moj kot kje smo ona danes
            oče bil ima moja kako govorim kdaj nikoli želim svojo še ga ljudje nisem prosim kdo samo vedno če treba
            imam iz biti hudiča dobro tam sta bilo bila mu res boš nekaj tvoj vem ime nič moje brez jutri nimam zdaj
            povedal svoj vreme ljudi more hvala mama mamo mati oh oprostite ubiti jih tukaj bom bomo kateri tudi vsi
            koliko več sto vrata všeč imaš kdor ura živijo avto ljubezen včeraj naj veliko vas lepa stane tega nisi
            moram tako ena ljubim nihče zgodilo bile moramo mislim čas rada knjigo prav moraš pet pod živi dežela
            dober prišel težek težka živali jim denar mrtev niso seveda veš zaradi mene tvoja morem rad lepo tej
            stvari imamo dela potrebujem kar eno dve fant svoje imajo pomeni reče časa svet malo razumem točno ampak
            gospod hočem hočeš mogel najbolj noč nočem pomoč rekel svojega rekla jutro domov prijatelj sva človek
            let boli tri videl ob problem dva reka bili berbersko bodi detajlih francoščina glasba govorijo grem
            hodil hudič irsko italijansko jabolko kakšno kjer leta moral najboljši nalogo napisal naredi naredil
            nizozemsko pesem petek pogosto pomagal poročil pride rečem skoraj slovenska slovenščina turško utrujen
            vaš vprašanja vprašanje vsak zjutraj zob človeško špansko ženska šel delaš dovolj gremo kajti midva
            mogoče morala morda najin nekdo nekje nikjer nisva nocoj onadva otroci otrok pojdi pomagaj povej povsod
            počakaj preveč pridi rabim sedaj spet srček umiri vidva zvečer čeprav žal dal misliš njegova govori mora
            svetu izgleda prej toliko vidim govoriti oči pusti star stvar žena živim abecede knjiga mleko piše
            prišla red telo šla šli list leto osem sedem vedel"],
        'LT' => [WritingSystem::Latin, 0.16, "aš ir to ar ji jis ne yra tai tu man kas kad į tas mano per buvo iš
            savo jūs ką jie mes labai kaip su be taip jam čia kodėl apie turi tavo jį reikia jo daug tau bet už ten
            dar jūsų nieko gali mane dabar esu nori esi kur tave noriu dėl mūsų mums kada nėra ant niekada nuo jos
            šiandien jai turiu jeigu jums jau atsiprašau ačiū dieve nužudyti tėti velnias kai visada gerai prašau
            tik tuo ją tą negaliu žinau rytoj jų būti niekas juos prie visi nežinau mama jus pinigų šis žmogus galiu
            buvau jiems pat šitą nors namo manau manęs tėvas bus žinai kol žmonės jei viskas nenoriu šitas turime
            namuose iki patinka galite vėl vakar kiek kažkas sakė šito daugiau padaryti mus vaikai gi kuris viską
            esate tavęs vis eiti kažką vyras šita stalo daryti tikrai laiko esame vos dieną vienas visą atsitiko
            žinote pasakė atrodo vaikas kartą toks naktį pats metų geriau nes pasakyti prieš koks galima buvai
            greitai draugas myliu oras tiesiog turėjo neturi gal padėti tavimi eik tikrųjų gyvena dažnai galbūt
            negali automobilis vieną anksčiau kuo visai žino galime mėgsta darbą geras eina štai žinoma nebuvo tris
            turite padarė galvoju manimi mačiau truputį norėčiau tiesą problema neturiu kalbėti mėgstu gero valgyti
            juo tiek sako niekur norite automobilį irgi kokia visiškai žmonių išeiti metais buvome negu nenori
            tikras arba ateik brangusis būsiu daiktas darai durys eime miręs mylimasis norime padėk pagalba palauk
            palik pinigai ramiai rytą sakau sakyk taigi turėtų tėte užtenka vyrai ypač ši šūdas visus žinoti pati
            tiesa darbo kitą sunku laiką tikiuosi valandą beveik namas tada duris nepatinka šiek laikas namą tokia
            juk nereikia išėjo pinigus diena dirbti knyga gyventi pradėjo pasakyk myli laiku šį anksti katė nė
            skaityti šitame atėjo prancūzų tomai labiau nežino dirba einu jauna viena labas policija sveiki vieni
            visur name argi metu abu visas greit miega oro ranka"],
        'LV' => [WritingSystem::Latin, 0.22, "ir es to ar no ne ko viņš tu man kas vai un kad nav bija tas esmu kā
            ka viņa var tev jūs mēs uz mani par ļoti ja tā viņi viņam daudz kāpēc jo savu būt bet kaut viņu tikai šī
            tevi šeit mana esi kur lūdzu nevaru mums labi lai šodien nezinu viss pie biju jums jau pēc dievs kungs
            nogalināt paldies piedod tēti velns jūsu tam vajag tomam vēl tik viņai nekad cilvēki vienmēr teica arī
            mūsu vari domāju viņiem gribu esam patīk visi mājās tiešām mamma pārāk nepatīk esat šis negribu varu
            tagad neesmu neko tur darīt gribi kurš pat bijis nekas zinu šo būs neviens mans bez varbūt tavs viņas
            cik tava vienkārši vakar vairs mūs labāk varētu atkal visu sevi izdarīt nebija cilvēks nekā jābūt viņus
            būtu kāds zināt diezgan tad jūtos dzīve vairāk vajadzētu draugs durvis naudu varam palīdzēt līdz sava
            varat mazliet šķiet runāt tika pats vajadzīgs zini dzīvo runā vien gandrīz neesi savas dzīvot manu tās
            grūti jā notika doties labs nevar pret viens bērni būšu cilvēkiem dzīvi dienu laiks šajā šīs kamēr mīlu
            rīt bieži jādara kādu nē viegli pateikt izskatās vispār bijām mājas tēvs agrāk citu iet nevajadzētu saka
            taisnība ātri kāda laikam vajadzēja gribētu nevajadzēja pārliecināts cilvēku iespējams ilgi sāka tāds
            īsti tiek daru domā gatavs grib nevajag parasti pirms ēst biji nāc atstāj atvainojiet bērns dārgais ejam
            gribam jāiet lieta mašīna māte mīļais naktī nauda nedrīkst nekur pagaidi palīdzi palīdzība pietiek
            protams puika roku rītā saki sūds tātad tētis vīrietis vīrs zēns beidz joprojām laika laikā sev pati
            dara nedomāju nesaprotu tavu visiem katru kādreiz pietiekami teikt vienu diena ceru darbu kārtībā nebiju
            nespēju saprast savā skaista slikti tajā trīs vēlos zina aizmirsu devās janni kopā noguris palikt sapnis
            spēlēt tikt vaina ūdens laiku angļu atrast laba jauna viena policija sveiki vieni visur darba visas
            miega"],
        'EU' => [WritingSystem::Latin, 0.19, "da non ez dut ni du bat naiz al zen egin zuen eta nire duzu dago hau
            nahi egiten zer hori dira zure bere behar izan esan oso zara asko joan nuen ditut nago hemen uste baino
            dugu nik ona dute mesedez etorri gaur ikusi ere inoiz ondo ari egingo nintzen nola zein gara baina eman
            ezer izango batean gure daude zergatik bihar hil oraindik utzi beti dituzu orain bai lagundu ziren kaixo
            zaitut urte ahal ditu ezin gertatu zidan mina gustatzen gauza hura zenbat noa etxean hartu ama izena
            atzo bakarrik didazu ikusten nirekin zerbait zuk edo egon maite bezala dakit guztiak hark sentitzen
            gehiago aita badakit dezaket haiek honek auto eskerrik gizon lagun noiz bera hiru berak zegoen batek
            etxera zuten egitea beharko zait dena diot denbora dizut lan diru arte duela zaude atea barkatu baten
            dirua horrek inork niri nor daukat egun erosi etxea zela buruz esaten handia nahiko neska nork nuke
            zituen zuela bizi berriro egiteko ezazu galdu zaitez zoaz jim beste aurkitu dauka duzun gustuko honetan
            joaten ordu pentsatzen zenuen zion bost ezagutzen gaude jaio jarri lehen zaizu guk jada mutil nahikoa
            dela arreba benetan egia esaldi etxe gogoko jakin jaten joango berandu berri dudan duen egongo ezta gabe
            hogeita moduz zurekin zuri bezain ematen iezadazu nau pertsona txarra ulertzen zenuke dituzte goazen
            inor itxaron lasai zinen zuek alaba batzuk berria bizitza egunero esango genuen ginen gorroto gustoko
            heldu hire itzuli kolore seme ahaztu azkar baduzu bete dabil dagoeneko dudala ederra emango entzun
            erraza gabon garagardo gau handi hasi hauek hona horrela ikasi katua laguntza munduko nirea pasatu
            pentsatu pixka utziko zaio zelan zertan gero gu hilda jende nauzu agian arren beraz dugun gaua goizean
            haien haur jakina jaungoikoa kotxea madarikatua maitea norbait sar geldi ahizpa aitak argia arratsalde
            asmatu aupa badakizu batekin batera bertan pasa doa espero dio hor ala esne autoa hamar jauna droga
            polizia ideia jan musika argi kontra hago"],
        'RU' => [WritingSystem::Cyrillic, 0.22, "я не у что это на в ты то он меня вы за мне с его от и мы она как
            тебя по много всё до её очень был их чтобы есть когда бы тебе ещё уже к кто почему ему сказал так они
            если больше нет вам надо здесь этого этом ни только было вас ей сегодня все никогда сделать будет а этот
            из быть нужно ничего тут может о сейчас чем хочу папа простите спасибо сэр убить чёрт была пожалуйста
            знаю делать мой нас всегда могу себя были где для хорошо должен хочешь лучше же эту эта но чего думаю
            господи мама него дома говорит просто ней моя нам вот тоже человек там можно какой нибудь куда эти всего
            домой такой завтра вчера им хотел должны чём буду один даже сколько без или ним деньги свой зачем теперь
            сказала телефон время себе люблю отец твой какие нравится хочет можешь дверь можем какая знал того
            случилось сказать давай тот сделал друг нельзя слишком об ну никто дети знает неё ваш полиция люди них
            после этой помочь оно хотите времени знаешь скажи будешь день кого туда ведь лет под думал тобой через
            раз три помощь немного этим нужен дело потому пойти опять такое потом должна видел мать свою при денег
            ночь действительно наш раньше машина поговорить жизнь любит несколько надеюсь свои кроме ребёнок тогда
            говорил пока каждый своей знать хватит две идти кажется два купил сад можете всех будем мои стоит уверен
            вещи делаешь дерьмо дорогая дорогой идём милая мёртв оставь парень парни подожди помоги пошли поэтому
            вопрос живёт мог думаешь жизни место говорить совсем точно часто моей твоя мной купить иди пришёл моему
            вообще найти своих слышал этому вечером скажите своего сюда дом похоже идёт машину видела нужна спать
            поехать собой вами понимаю знаете вместе работу произошло месте комнате извините скоро давайте извини
            правда над конечно ладно прости рост спокойно стой утро такая перед давно одна ваша"],
        'UK' => [WritingSystem::Cyrillic, 0.22, "я би не що у це на в ти він чи ми за ви з ще мені та вона і дуже
            мене чому по тобі його до вони як був зробити про щоб ці може є треба цього сказав тебе було вже коли
            так вам її ніколи сьогодні вас від добре б мій була все а робити тут більше де о із бути цей хочу йому
            вбити вибачте дякую пане чорт всі немає хто знаю ласка потрібно нас щось нічого але якщо для хочеш ця
            нього лише буде були цю зараз будь думаю боже господи мама мамо тато можеш додому хотів просто вчора моя
            нам подобається багато там їй який зробив можу ніхто й ось така має завтра гроші хоче можна їм вдома
            чого теж буду один усе без ним цьому їх сказала телефон яка батько скільки себе хтось люблю завжди знає
            повинен навіщо каже здається навіть трохи самі ні знав учора під собі чим бачив мати того хіба куди
            давай людина допомогти друг зі двері тепер насправді ну цим діти ваш люди них слід піти колись досить
            сталося гаразд таке зробила такий цікаво час роботу скажи хлопець день кого міг тобою хотіла після твій
            через знаєш років любить ж раз три маю сказати саме мною знову свій хочете грошей думав ніж які дитина
            щойно свою пішов знати занадто будинок наш машина ніч неї можливо мало краще майже тільки йти мої бачила
            потрібен маєш мав робиш потрібна життя гадаю сподіваюся два усі допомога можете раніше говорити адже
            вибач допоможи дорогий залиш зачекай звичайно кохаю крім лайно люба мертвий мусимо поліція потім ранок
            речі спокійно стій також тоді тому хлопці ходімо іди їхній знаєте думаєш разом грати купити ім'я прийшов
            мабуть працює свого поговорити свої поїхати говорить маємо їсти новий точно часто твоя часу туди швидко
            якби розумію зміг такі певен купив машину вами живе скоро давайте можемо школи правда над або бачу мушу
            справа перед давно одна ваша"],
        'BG' => [WritingSystem::Cyrillic, 0.33, "да не се е че аз го на в ти си ли това съм той ми трябва за ви ще
            мисля с от и му тя какво как по много беше до тази те тук може нещо няма този още са искам ме има мога
            защо само което бих никога ни къде вас добре искаш нищо един а знам моля бях всичко благодаря дявол
            съжалявам убия кой всички сте кога сега нас наистина ако вече бъде когато повече дали имам теб днес
            винаги добра през но тези време сме ние господи мамо татко него можеш баща обичам толкова просто една
            моя която малко като вкъщи след там към никой имаш казах майка така утре каза хайде колко човек вчера
            някой хора най бъда нея бил вие бяха без или работи преди пари докато сутрин ѝ едно нощ правя какъв иска
            изглежда говори каква можем приятел врата случи говоря които кажи друг дойде нямам бъдеш имаше отида
            също виждал добър харесва чух обичаш помощ имаме трябваше направя после дори ето направи доста който
            вратата мислех работа виждала всеки нали колата кого под хората път ден три правиш искал обича години
            видя знае защото знаеш извинете стана неща зает сигурна при бързо казва седмица сигурен пред прави деца
            твърде искаше моята със щастлив кажа две тях два място заплата миналата някога няколко можете нещата
            понякога тогава минималната ами върви ела идвай майната мамка момчета мъртъв навсякъде никъде някакъв
            онова откъде полицията скъпа скъпи спри стига хей чакай често пак във свърши помогне година мислиш кон
            въпрос стаята мисли разбира голяма става ходи точно иди всяка забравих коя късно онази приятели ходиш
            право въпреки дълго къщата нужда стая дете веднъж взема купя палтото остави видях дума език колкото къща
            направих видим знаете дойдеш красива родителите твоята френският даде гледай можех отново щастлива живее
            проблем помогнеш отиде живот помогна скоро извини знаеше над кара кои момче прости спокойно стой тая
            убие утро"],
        'SR_CYRL' => [WritingSystem::Cyrillic, 0.29, "је да би сам не у се на ти си ли што то ми он за ви су није ја
            шта и му од она нисам по ово много ће до смо те их овде био може треба како га са све ме има они вам
            зашто само бих још када молим вас рекао који а из знам данас као о ћу сви тамо зар ништа ко нешто увек
            сте већ никад нико хоћу сада нас желим ако али могу тај имам бити добро где мислим било знаш видео људи
            кући буде време пре мама мој неко ниси него била можеш ствари сутра можда јеси веома нам посао колико
            више јуче имаш требало нисмо ради волим човек хтео зна им хоће своју уради без или новац телефон тако
            кад себе јер нећу моја вечерас твој хвала стварно каже отац свој жели говори воли морам урадио томе лепо
            уопште врата иде његов немам знао помоћ свиђа идем могао хајде радим нису рекла срећан урадим времена
            ваш овај после ауто нисте разумем овој даље доста буди кућа морамо тачно јој оно неће верујем њега пут
            мораш своје дан изгледа под реци које један ћеш три док живи због пуно имао моје идемо јесте године
            одмах дуго баш дођи дана превише наш волео желео мислио први тога хоћеш боље дај пријатељ такође деца
            мајка купио никада ову око толико мало собу јутро били дошао код две мора два будите прича сад добар
            хтела њим дао довољно мном опет можете будем бисмо веруј видети врло дођавола драги жао желела живети
            којег мртав негде недеља нећемо нећеш ноћ смем срање убити умрети целу цео човече јесам њен њихов њу
            вероватно ове твоја год очекивао често исто помогне књига поново тобом ускоро година мислиш десило књиге
            отишао питам једе ћемо место мисли према урадиш престани иди право дете видела остави видим која врати
            проблем помогнеш извините јако живе живот скоро тешко можемо школи извини"],
        'MK' => [WritingSystem::Cyrillic, 0.32, "да би не се е го на во ќе ти тоа си дека ли што со ми за сум ја
            многу ова и му од мене нема по беше до те зошто сакам тој тука таа може треба како уште тебе ги сѐ
            мислам сите ме има можам јас каде само веќе ни ништо никогаш а знам кој одам нешто оди сакаш сте биде
            навистина кога сега нас ако нив неа дали имам добро било ајде никој но повеќе време сме ние рече боже
            мама татко тато мој него била дома можеш бев денес некој секогаш просто една еден помош можно колку сака
            тие толку имаш требало така утре можеме малку човек вчера им таму требаше оваа бил вие без или работи
            бидам пари можеби беа ѝ едно себе моја молам каже морам правам овие сакал случи луѓе кажи друг немам
            имаше мојот мислев имаме помогнам еве додека луѓето дојде после овој направи доста зарем твојот вратата
            работа колата мораш кого сакаше дан изгледа под фала ден кажам нели три правиш одиме пријател години
            знае знаеш баш можел видел извинете стана немаше најдам при допаѓа направам сигурен пред прави дај одиш
            подобро деца мајка кај реков порано нѐ кажа две мора зборува два доволно добар каков ноќ воопшто знаев
            убаво дури неколку благодарам господе дојди запри момчиња мртов нашиот неговиот нејзиниот нивниот никаде
            полицијата помогни понекогаш потоа преку секаде секако сето смири тогаш ѓавол љубам твоја среќен често
            исто пак помогне собата мислиш кон затоа недела премногу ред видам помогнеме место најдеме низ мисли
            разбира својата точно престани зборувам смее можев сакав секој стави право надевам бидеш дете видов
            мораме твојата јавам купив остави куќата најде која зафатен јави животот јаде даде купам верувам врати
            имаат некогаш вели среќа требаат живее проблем помогнеш јако прашам отиде почна живот помогна скоро
            тешко извини знаеше над барам кои конечно ладно момче прости убие утро"],
        'MN' => [WritingSystem::Cyrillic, 0.17, "байна тэр би энэ юм нь ч гэж бол байсан уу юу л вэ чи миний хүн нэг
            байгаа надад үү бэ бид биш та маш сайн хэн ямар байх намайг шүү дээ болно түүний одоо энд хэрэгтэй чиний
            хоёр их байв түүнд чамд чамайг ёстой түүнийг гэсэн үнэхээр хийх гэдэг явах тийм тэд болох хэлсэн үгүй
            ирсэн хийж болж чадахгүй гэртээ гэхдээ харин болсон яаж ийм таны маргааш үүнийг яагаад байдаг өчигдөр
            мэдэхгүй хэзээ дуртай бас хаана өөрөө шиг мэдэх ирэх дараа дээр байлаа мэднэ аав хүмүүс танд хэл өнөөдөр
            илүү зөвхөн явсан дахин сайхан нас бидэнд чинь хүсэж бүх хэд хүү болохгүй хэрэв өмнө зүйл муу даа өглөө
            цаг олон тухай гэр бүгд хэрэггүй чадна мөнгө хүүхэд минь бодож манай магадгүй эмэгтэй охин өөрийн машин
            найз хэрэг байж ах ээж бага нэгэн байхгүй өөр баярлалаа билээ гэдгийг өдөр эрэгтэй үед түүнтэй болов
            шөнө ээ бүр хийсэн тэгээд нар хэдэн үг санаа хэлэх зүгээр тэнд хүний надаас явж ажил шинэ яг бидний гэвч
            орж уучлаарай мэдэж залуу чадах удаа авч хамгийн яасан талаар харж байжээ таныг тэдний мөн ярьж бүү арга
            ярьдаг битгий ирнэ хэцүү хаашаа дургүй гээд хамаагүй өнгөрсөн жил хэлж итгэлтэй байгаагүй хангалттай
            авсан орой хар учир төлөө цагт дахиад үргэлж маань хойш газар сэтгэл мэддэг болоод аль байгааг ингэж
            баян баяртай хүссэн бурхан авах хүртэл тэгвэл гэдэгт дандаа амьдрал зөв долоо завгүй чаддаг өгсөн харсан
            итгэж бүсгүй олж өгнө амьдарч ганц урт алга барьж гэвэл ингээд амьдардаг асуудал унших бэлэн хамт эсвэл
            аваад эх үе гэтэл ажлыг буцаж хүйтэн чамтай цагдаа эгч сонин тоглож харагдаж хүлээж үүнд ус учраас
            өөрийнхөө дотор үнэн дуу дөрвөн өөрийгөө биднийг яах худлаа ширээн байдаггүй мэнд сая сонссон танай
            унтаж эдгээр үнэтэй буруу хэрхэн эрт нөхөр тэгж байшин голдуу удахгүй хот өнөө жилийн ойлгож хэнд үүний
            ой нэр орсон хоол үнэндээ ер над ир"],
        'AR' => [WritingSystem::Arabic, 0.10, "في و أن لا من كان هل لم إلى على هذا أنا لقد ذلك هو ما هي عن هذه كانت
            هناك أين هنا أنت كل لماذا ماذا مع ليس لن لي كنت له تلك هم شيء أريد كيف إن اليوم أحد يجب الذي آسف أبي أمي
            اللعنة سيدي المنزل لك نحن أي إنه عليك أحب فقط تريد حتى جدا بعد يا أخرى أعرف الآن المال إنها الباب أبدا
            الله قتل مات شيئا أكثر لدي متى يكون أستطيع بدون كثيرا علي عندما لديك قال لست قد التي قبل دائما لها إذا
            الناس يمكن سوف منذ أعلم يكن مرة يريد وقت حدث لكن يمكنك معه كي الكثير جيدا معك يحب أنه أيضا البيت حقا
            فضلك أحتاج السيارة أعتقد معي بحاجة كذلك أليس الرجل الماء بها الوقت يوم يعرف ذهب لو بعض فيه الشرطة رجل
            بدأ مجددا تعرف تعلم توقف جيد عنه عند أظن أو لديه بين العمل الليلة كما كم غدا يعلم أنني بذلك تفعل يبدو
            يوجد جداً بسرعة ذهبت غير لدى الأمر عليه أنتم الصباح تستطيع نعم قلت قليلا إليه ليست صديقي كانوا هكذا ولكن
            البارحة حياة تحب كلّ أخي ربما ولد سيارة يعيش الذين شكرا الحياة اللغة الذهاب عاد يمكنني تكون مكان فيها أم
            الجميع واصل ينبغي دعني آخر أصبح أنّ عندي منه أفضل الطريق نفسه يعمل للغاية هيا منزل مني أحبك أرجوك أعتذر
            أفعل أمس أيها إليك إنني اترك اذهب الأولاد انتظر اهدأ بالطبع تبا تعال ثم حسنا ساعدني سيد سيدتي شرطة شيئ
            طفل عزيزتي عزيزي عنها فعلا قل كلا لأن لأنني لأنه ليسوا ليلة مساعدة منها ميت هؤلاء وأنا وهو يكفي جميلة
            ألا عنده فعل أنك العالم قام الى تكن أخذ حاول حياته رسالة يذهب أراد بإمكان بك المستشفى الحقيقة علينا واحد
            يحبّ سمع يستطيع الغابة انا دخل رأى يتكلم بإمكانك تبدو لليلى هن أكبر الإنجليزية غرفة مثل كبيرة شخص أتى
            أنها جديدة واحدة أكل الأرض القبائل بهذا شهر مال تلو وهي بي قوي"],
        'FA' => [WritingSystem::Arabic, 0.33, "می را است از و به در یک من او نه این که نمی برای شما بود با کرد تو
            کنم باید ما آن نیست هیچ های شد کند دارم چه خیلی آنها دارد دوست همه شده خوب تر چیزی خواهد خواهم هم ام کن
            آدم اش ها همیشه روی بکش لعنتی مامان متاسفم مرده ممنون خانه کنی اما شود دو کم امروز دیگر وقتی هستند هرگز
            آیا اینجا کنیم کرده فقط چیز پول کردم بعد کنید چرا الآن اگر بودم تا بابا خدا قتل کمک فکر ای یا هر کردن
            کنند بچه بدون گفت پس خود کسی قبل نیاز کار اند ولی کجا فردا بر صبح هست هنوز دست زندگی دیروز انجام آنجا آب
            داد پیش راه تواند وقت باشد مرد دهد روز مرا لطفاً ندارد دارند هستم بسیار صحبت وجود بیشتر نباید کافی بار
            خوبی مردم پدر ساعت توانم سال مانند بد پسر چطور داشت نام تنها آید ی ماشین شب حرف داری ات صبر بزرگ چون
            بهتر مادر دنیا بازی بالا آمد باز بیش شروع رو کردند شدن زیادی نکن برادر زمان بی استفاده دهم عاشق تمام
            بهترین داشته رفت ندارم همهٔ جواب دارید یکی خاطر شوی خوش آنچه دانم درست نظر اندازه چیست طرف شوند فراموش
            یاد توانی سه حالا هستید خواهید زیر اون خواهی خودش بودن توان مورد نامه چقدر حال اینکه نشان هیچکس هنگامی
            شدم هستی همین انتظار رود دادن کاری لطفا اشتباه نگاه اتاق جدید حتی آخر دیر پلیس برد گوش سر دیگران قرار
            خورد داریم طول نیستم سفر زیاد پیدا آینده زد نکنید کوچک دور هوا گرفت خانم گفتم آروم آقا اونو اینو ببخشید
            بذار برو برین بگو بیاین تورو توی خب خدایا خونه داره دوستت دوستش دیگه عزیزم لعنت منو میتونم میتونی میخوام
            میخوای میدونم میشه میکنم میکنی میگم میگی نمیتونم نمیدونم نمیشه همون هیچوقت واقعا وایسا چیزا چیه چیکار
            کافیه حقیقت البته بیا امید شاید ترین اتفاق مثل چند طور کمی اجازه شهر آدمی درد مرگ بینی مال"],
        'HI' => [WritingSystem::Devanagari, 0.47, "है मैं नहीं हैं में वह क्या का से मुझे हूँ के तुम था को हो यह एक
            आप की ने रहा पर बहुत और तो भी कर गया वे हम कुछ उसे उसने कि रही थी मैंने मेरी तुम्हें रहे साथ किया सकता
            मेरा इस लिए चाहिए बात थे कल सकते होता करना अभी ही कोई क्यों आपको मेरे दिया करता मत हुआ मदद सकती उन्हें
            उस चाहता पता यहाँ ज़्यादा हमें अच्छा सब कभी आज होती पास घर करो कौन होते आता काम अपने गई बारे कहाँ किसी
            रात लोग पसंद वहाँ तुमने हुई चाहती तुम्हारा वाला उसका करती गाड़ी आपका दोस्त आपकी मुझसे उससे पहले कब कैसे
            प्यार करते उसके अब हुए दो आदमी कहा होगा लगता समझ आ जाना तुम्हारे छोड़ पैसा उसकी जानते हमने दे अपनी लोगों
            करने अगर हमेशा उनके भाई गए चाहते धन्यवाद पिता बाद मर माँ फिर दिन पैसे जानता बच्चे वाली हूं सुबह हमारा
            तरह देखा ज़रूरत लड़की उन्होंने साल तुम्हारी ठीक देख अच्छी नाम ऐसा अपना जो हमारे तक सबसे जा आपके तुमसे
            वाले पानी कितना आया ना जाओ बताओ कितने बड़ा शादी हर तीन आओ इतना वैसे लिये चलो चीज़ पापा बहन बच्चा सच बता
            सभी खाना बस दीजिए रहता आई ऐसे देखो लो हाँ गयी दी बाहर बंद लिया शुरू थोड़ा समय कहते कोशिश गये जवाब जब खेल
            जाता मिल लड़का शायद आपने कई पढ़ बताया बार हमारी इसे उनकी जाती उसको कीजिए जल्दी दोनों मिला सुंदर लग होने
            भगवान आती बड़ी फ़ोन भूल सारे तुझे क्योंकि छोड़ो माफ़ पढ़ाई बोल जाने बजे करनी पीछे यहां लगी वक़्त सवाल ले
            अच्छे गाना लगा इसका लेकिन न अकेले कम कुत्ता तब दस उत्तर आना ओह जिस ताकि तुमको दरवाज़ा बातें बोलो मालूम
            यार रुको लड़के शुक्रिया सिर्फ सुनो सोचा हों ये कितनी जानती दुनिया देना पूरी रहते रहना वापस पागल उनका
            पुलिस विश्वास लाल राजधानी सेक्स जन्मदिन याद प्रश्न शहर किस खाली गलत चला सही हवा अरे"],
        'AF' => [WritingSystem::Latin, 0.40, "te ek nie is het n die jy se na in en hy u dit dat my jou sy al net
            ons sal hierdie was van hulle om vir of wat so op baie kan gaan oor wil as met hom wees nou wie moet aan
            praat toe geen haar weet doen maak hoe sou hoekom sien kom asseblief uit dink julle waar nog by maar
            daar tot gedoen gesê hier hou hê waarom dankie jammer goed altyd moenie glo kinders daardie wanneer help
            gemaak iets nodig nooit laat alles sê dood mamma huis dom gesien gee deur bly mal niks kyk seun ook werk
            alleen word geld bus kry terug weer kon niemand vergeet mag weg soos sonder vader bang iemand sit eet
            meer moes ken goeie nuwe vandag vis dis vind slaap tyd vertel voel reg dra jim bietjie koop soek beste
            nag gekom lief saam verkeerd teen water vat genoeg almal ander besig gister suster kar vriend drink mens
            mense lees seker woon graag jaar begin daarvan kos lank regtig skryf speel verander gewees môre broer
            onder twee benodig heeltemal lewe lyk naby beter neem drie enigiets gebeur lug maklik vertrou vriende
            vrou vuil watter kind luister vol hoeveel stadig miskien polisie breek dalk gebore gedink gekoop gesit
            hare lieg ryk verstaan vinnig tale bed haat lekker sag tien nee eerste gegaan gehad groot vraag kamer
            pad bekommerd gehoor geleer gepraat gevra gewoond hardloop huil hul jouself kêrel laas meisie moeg oop
            ouer ouers raak ruik seer skoon spandeer stem verkoop wag wens brief elke gebruik gelukkig naam ontmoet
            probeer steeds keer dus dokter hulp tussen volgende aandete agter bagasie bekommer belangrik bestuur
            daaraan dieselfde enigiemand gedra gegee geskryf gesondheid laaste myne olie onderwyser onthou ouma
            rekenaar reëls reën saak sleg soveel stelsel swart swem venster verloor hoop val nat week hallo tande
            wonder sinne motor sopas ware kontak"],
        'SQ' => [WritingSystem::Latin, 0.40, "të te i a e në është nuk se po për ne më di pas që u si ta unë me do
            ku shumë janë pa një dhe ke ajo ka mund para ti por ai kjo duhet mirë ishte nga kam jam ju tha edhe dy
            këtu ky jo pse tani vetëm tij këtë lutem çfarë kemi mos asgjë mua kur tre atë keni kanë im kishte ata
            jeni ato kurrë gjithë dua shtëpi kush isha nëse ishin pak jemi gjithashtu diçka deri këto shkoj ime disa
            bën gjithmonë bëj megjithatë ty mbi tjetër them çdo pëlqen atëherë apo jetë atje ç'farë ndonjë qenë bëri
            yt kështu parë nën fjalën pastaj duke shkon saj time t'i fëmijë shkojmë gjuhë kohë duket sepse thashë
            bërë ende nevojë askush vjen kisha tyre telefon gjë ide ditë tuaj emër keq akoma sot thotë së tonë erdhi
            eja jote gjithçka gjatë flas madhe herë asnjë zoti pesë bukur nesër faleminderit mëngjes pjesë jap
            tashmë vërtetë juaj qe kaq vetë aty kaluar lehtë ashtu flet gjitha marrë shkoni fundit mendoj shkojnë
            dikush makinë punë tek tjerë cila bësh fortë katër ndërkohë kërkon brenda madh njerëzit gjashtë këtij
            bëjmë tillë njeri shpresoj frikë gratë kuptoj mundësi sipas bëhet cili fjalë pyetje reja kërkuar plotë
            ndonjëherë përveç problem tim muaj shpejt vend ketë lartë ndryshe njëzet bëjë hapur kërkoj punon
            përgjigje vërtet asaj jashtë përgjigj shikoj vitin huaja libër lule ndihmoj pëlqejnë sapo shkosh shume
            sigurt t'ju nje shko vdekur burrë bëre derën djalë dëshiroj këta mërë natë ndihmë ndoshta nëna ose polic
            s'ka vrarë zemër kundër mbetet rregull tjera turqia veç mora besoj ndaj bëni ditën fund gëzuar jeton
            qyteti shkoi tona pati jem prej atëhere autoritetet dakord dakort mbeten propozoj përpara qarku
            rezultatet seancën shtatë tetë thonë vendi mira ardhur bashkë bëhen gabim humbur doni policia probleme
            problemi fort gra paska tamam libri mire kete pune"],
        'AZ' => [WritingSystem::Latin, 0.13, "o bu mən ki bir nə çox var mənim heç də deyil idi mənə ev sən və üçün
            onu bunu onlar daha niyə hər yaxşı biz onun elə şey edirəm istəyirəm sənin ona kim siz bilirəm sənə kimi
            hələ məni baş ilə gün bilmirəm artıq etmək indi edir yox get necə burada kömək zəhmət başa getdi yardım
            olmasa səni vaxt etdi sizə bilər olduğunu yoxdur belə bizə sizin evə olacaq öldü şeyi sonra ora gecə
            harada istəyirsən ola edə gəlir dedi gəl lazımdır səhər bilirsən hara olun bunun ən bizim pul oldu
            deyiləm getmək olub qulaq verin edin qədər ol amma istəyir nədir nəsə pis əgər iki olar əvvəl sizi böyük
            həmişə bax davam orada sadəcə gəldi sevirəm biri haqqında telefon bütün dəfə üzr qal olan olur onlarla
            xahiş baxın demək dərhal cəhd tez adam hansı neçə bizi üç istifadə tərk düşünürəm yəqin onunla bilmir
            haradadır idim zəng burda görə istərdim fikir axşam bəli deyir haradan səhv təşəkkür uşaq insanlar
            həqiqətən məncə nifrət sabah bugün ver deyildi gözəl maşın yalnız saat danış etməyə gedir kimsə qadın
            yerə yoxsa yeni sakit gələn istəmirəm məndən sevir verir geri cavab həftə öz bilmədim etməyin gedin hə
            qapı söylədi bilərsən gedirəm gəlin kəs sənlə yaşayır çoxlu polis ehtiyacı olmaq özünü verdim uzun kişi
            başqa bura edəcəm getdim hiss qan xoş yaxşıdır yenidən bəzən istəmir əla olsun asan etdilər həyat tanış
            yaşayıram yemək çətin əl problem onların verdi yalan bilərəm danışır evdə gəlib hamı həqiqət keçən
            maşını xoşum əlavə onları bacım bilirsiniz bəlkə etmə getdik götür qardaşım allah doğru lazım allahım
            bacı bağışla bilirsinizmi bilmirsən burax buraxın bəs cəhənnəm cənab dayan dayanın deməli deməyə
            deyirsən deyirəm dostum düzdür düşdüm düşmürəm düşürəm elədi elədim eləmə eləyir eşidirsən eşit gedirik
            gedək guya görmüşəm görmədim görürəm gözlə gözləyin gəldin gəlirəm gəlmə gələcək hansısa hərdən hətta
            imiş istəyirik kimsənin ilk bilir iş buna olma başladı dedim yavaş onlara ala düşündüm olduğu insan yer
            aldım gördüm günü problemi"],
        'UZ' => [WritingSystem::Latin, 0.12, "o bu bir har u bor men nima bilan ana va edi emas kerak mening uchun
            ham qayerda bugun hech yaxshi ammo yo'q bo'lib menga deb juda qanday bo'ldi agar uni biz ko'p hamma sen
            narsa odam nega yerda bo'ladi senga kim kecha uning siz bunday keldi mumkin shu faqat bormi albatta mana
            meni uy yomon qachon ayol qildi ertaga keyin bola bo'lsa ketdi rahmat ish javob balki iltimos ustida
            hozir to'g'ri sizga olib uyga bo'lgan ekan ular sening etdi shunday unga salom seni buni eshikni haqida
            boshqa xohlayman ko'raman o'z oldin qaysi chunki bizning aytdi soat qancha esa bolalar otam dedi qil
            bunaqa aytaman endi oldi kel qayerga emasman issiq pul yana bunchalik bosh boraman ishlayman istaysan
            qilyapsan qilish gap biroq o'zi sotib barcha bundan katta bo'lmaydi yangi boshladi qiyin bizga edim
            olish yordam qiladi berdi yoki o'tgan yil keldim biri aql vaqt keladi telefon biror davom qaror
            bilasanmi o'qish uzr degan bordim nimaga o'qituvchi odamlar bo'lishni kelmayman o'lasan xonada qoldi
            ajoyib jim oy harakat mendan kabi hali birinchi buning to'rt bizni ovoz qila aslida qilib aytib ushbu
            nimani besh kutib lekin bitta butun oq berdim erta joyda emasmi sovuq baland kimni o'ylayman oz yashaydi
            yomg'ir aka biron ota ahvoli bo'lasan keyingi borish ishim qolasan maylimi olasan olmayman uxlayapti
            uyim yashayman birga bilmoqchiman nechi o'qiyapti olamanmi olasanmi tugatishim xohlaysan xohlaysiz
            yeysan yoqtirmayman bilaman olgan bergan o'ylab kishi bordi kelgan bo'lmagan edik ayollar o'sha botir ob
            berish kelib birov akam bugundan qilamiz sizni ayni bilmadim deydi doim oldida necha ahmoq allaqachon
            ayt aytdim aytgan ayting aytmoqchi beraman bering bilasan bilasiz bilishim bilmayman bilsang bo'laman
            bo'lardi bo'ling bo'lish bo'pti bormisan dedingiz desam do'st do'stim doimo edilar edingiz ekansan
            emasmiz emassan emassiz erkak ertalab eshik eshit eshityapsanmi gapir gapirma haqiqatan ichida ishla
            ishni istayman janob kechirasiz kechqurun kelaman kelasan kelganman kelish kelyapti ilk bunga dedim
            bilar oti rost ega bas aro"],
        'KU' => [WritingSystem::Latin, 0.38, "te a e da xwe û ya ew ji de ez li min bi ne di du in tu em me ku wî wê
            jî çi kir hûn wan van ba vir ê hat bû din dike ev we vê pir ve lê be dikin heye her ye bo hene divê
            dikim dibe dê re ber kirin bin baş hemû çawa malê bûn kî îro gelek dixwazim kes im bikin were tenê î
            here tune ser bibe tê dest yek got bila bê kerema bike vî roj niha hez yê çima hatin êdî kîjan zêde
            dikarim dikî bûm çend hev bikim dît tişt dilê sê wekî navê dibêje bawer dikare kê xweş dema pê mal
            kiriye zarok bavê mezin hîn berê heta jê mirov ava yên herî nekir nas nû bilind dizanim çû serê kêm
            dibin sibê tiştek dixwazî nekiriye bêriya asê bikî hevalên bûye derî bar dibim nake dide çavên jin mala
            nekin bide alî kengî kesek yî baz berhev dizanî zû qet dikir rast hinek nakim benda bibin spas derê
            bibîne dikarin çar didin karê nabe nakin rê derbas salî pêk mirovan piştî çûn kar bidin roja paşê tên
            dijî diçe yekê pîroz nizanim aciz kesên wiha gerek jina caran destê navbera bîr pênc avê cihê pêwîst
            gelekî mirin mêr aliyê bibim diçin hevalê nayê gund dirêj xuya eger alîkariya paqij kesî hatiye tiştekî
            dikarî wisa şer dixwaze bav girtin ên birayê dev dixwazin xwar dîtin serdana nikarim rastî gotin hin
            bidim ciwan duh mîna hebû fêm neke cuda daye erdê rojê yekî derbarê rêya bûne dîsa tim bibînim berdewam
            belê şikand bajêr gorî weke xwedî bira laşê derdora dengê biçim paytexta dûr belav gelo demê gava tiştên
            qasî germ bibore bibî bêje heval xirab xwişk şev destên biçûk cîhanê nava dinya sor fêrî hinekî sar
            bigire wek pere hey zor hate gel bên sih bela heke red ger kalo yan name hewa daran kete vize"],
        'SW' => [WritingSystem::Latin, 0.33, "je la ya kwa wa na ni tu ana cha una au katika kuwa hii kama yangu
            yake za mtu yako sana kufanya alikuwa hivyo hiyo kila unaweza kuna nini zaidi yeye kwenye kitu bwana
            wake mimi wewe moja nina wangu watu hapa hilo kwamba lakini hakuna sasa wako wakati tafadhali gani
            kidogo lazima sababu wapi rafiki bila baada huyo nyumba usiku yote ile asante langu bado kabla kesho
            ndio yetu alisema huko mbili nyumbani pesa watoto kutoka leo gari kweli mtoto nani nataka sawa aina baba
            mama juu ilikuwa kazi changu huyu wao wote yao hana bora karibu sina hapo mlango nilikuwa tena ulikuwa
            ikiwa sio siku habari kati kubwa kuliko saa haraka unataka wana chini mbaya nia kula ndani nzuri rangi
            anataka ipo lini najua hili jambo kuhusu kumi miaka niko huu kabisa njia nyingi sehemu chakula anaweza
            asubuhi mkuu niambie pia unajua wetu lake muhimu mwaka nguvu vizuri zote raha huo mpya mwalimu mzuri
            siwezi vya muda chako jana kijana kufa mbona msaada polepole sivyo tuna vile hali damu duka hivi macho
            mmoja moto mwezi sauti simu ukweli hata polisi baridi kadhaa kulala maji mengi mkubwa napenda ngapi
            shida mara hadi jina ambayo chumba hatua hicho hiki kamili kifo kusafiri kwenda mbali mchana naye ndiye
            njaa sita tano tofauti wengine yuko zuri alikuja bunduki chukua dada hapana hatuwezi hawezi lile mume
            nadhani naweza ndiyo niliona nitafanya unafikiri wenyewe kali afya akili amani chochote furaha hizi
            kelele kupata maalum mrembo msichana mwenyewe mwili pekee safari sidhani vitu yeyote zawadi fulani
            hatari hufanya inaonekana inaweza jinsi jua kamwe karibuni mafanikio mambo mbele mvulana mwisho nchini
            ndugu siri tabia tisa tunaweza uhusiano ujumbe wageni wawili zake zamani dunia nje alikwenda amefanya
            amekufa ameuawa anasema angalia atakuwa fanya funga fungua hao hawa huwezi ingawa ingia kimya kuua
            kwanini labda mke mna hizo mwa binti lako sisi vita acha haya chache huna kaka kasi kundi basi meno
            sigara hewa pana"],
        'CY' => [WritingSystem::Latin, 0.31, "i yn a e da mae mi o dw ar ei ni di y ddim wyt wedi am ein i'n os
            roedd fy bod mynd yr ti hi hon yw beth chi rhaid dych mae'r eisiau iawn ydy hwn ti'n hoffi gyda dim dy
            gwneud gwybod oes hynny wneud gen dod fod ble fi hi'n chi'n eich nhw yma bydd ond pryd i'r siarad ci
            mae'n cael dyn eto gallu hyn â diolch nid pam pwy sut ydych dweud faint maen gan nos newydd arian dwi
            ffrind byw does fel dysgu mewn o'n rhy drws gweld heddiw hefyd nawr plant rydw yfory lle mor nhw'n ôl
            darllen dda dydy meddwl o'r rwyt bwyta ni'n yfed byd byth dyma marw oedd rydyn unrhyw yna car adre amser
            cartref ddoe dydw e'n enw peidiwch gi neb brynu doedd dŵr edrych gweithio hapus paid yw'r ef angen aros
            astudio cariad deall dros dwyt efallai erioed fe ganddi helpu heno hwyr iddo llawer mwynhau popeth prynu
            rhywbeth waith wnest wrth wythnos ydw yno ac barod braf bryd bwyd chwaer dwi'n dwlu dylet dyw esgusodwch
            ewch fawr ferch fynd glaw gwelwch gwisgo gwnaeth llygaid methu swydd weld wnaeth hen nesa dro gar tri
            aeth agor ail amdano anghywir araf arfer arhoswch ateb bawb bethau bobl byddaf caru chwilio croeso
            cyfarfod cyn cysgu cŵn dach daeth ddinas ddrud digon dilyn dydd dydyn dylech dywedodd erbyn fab ffilm
            ffilmiau ffôn fydd gadael gael garu ginio gwaith gwrando gyfer gyflym hanner hoffi'r iddi ifanc llawn
            llongyfarchiadau llythyr myfyrwyr oed oer ohoni onid parch rwy'n rŵan saith swyddfa sy'n unig ydyn ym
            ymweld yng problem achos bachgen byddai chdi drwg dyna gallaf gwell heddlu honno hwnnw mwy nac pawb
            plentyn plîs rhwng rhywun rwan rwy rydych sydd trwy ychydig dal fan a'r adeilad adnabod adref adrodd
            aethon allwch allwedd dau allan win pensil thi"],
        'GA' => [WritingSystem::Latin, 0.37, "i a tá an is sa ag mé ar í na é in le bhfuil ní seo agam níl do tú go
            mo bhí liom ba sé maith cad leat féidir sin raibh as rud agat má cén orm siad cá dul ach agus aon cé
            duine dhéanamh leis ea gach anseo sí anois ort atá fear táim nach air gur mór mhaith chuaigh dúirt fáth
            sibh mar caithfidh chun déanamh dó léi gan aici ansin carr chonaic conas rinne éigin fhios iarraidh duit
            ná níor ann ina teach ó obair iad mise leo ithe cara dom againn aige faoi inniu muid teacht tháinig
            bheith rá acu airgead céard daoine fuair thoil tar féin nua scríobh fearr amárach beidh lá ainm amach
            cheannaigh nuair cailín chomh chuir dtí labhairt níos uaim t bhean bith grá inné leor ól arís athair
            bean bhur buachaill doras déan fós mian linn aithne chónaí dhá don focal isteach léamh abhaile ais
            bhaile faoin labhraím rachaidh trí san abair brón dúinn oíche páiste thar tusa uirthi hata bhfaca chara
            chéile cuir gcónaí hálainn mac mhéad táimid uair úsáideann thú stop bí eile amháin caint ceann ceapaim
            chuid díreach fheiceáil insint ndáiríre ocras páistí rith thug éisteacht agaibh aontaím beag cathain
            ceart orainn orthu tabhair téigh bheidh bhris breá ceist chailín chodladh d'éirigh deich dheartháir
            dheirfiúr fháil gorm iníon m'athair mháthair mura mó nár réidh sásta teastaíonn tinn tuirseach uainn áit
            beagán bheadh deir dóibh feic fáil libh maidin máthair míle roimh siúd uile bás bíonn caitheamh ceol
            cheannóidh chugam cosúil cúramach deacair dearg deireadh eolas fan fhaca fhadhb fágtha féachaint glaoigh
            gá imeacht iontach ithim locht luaidhe luath luí lán léinn mall mbeidh minic nuachtán nílimid
            príomhchathair riamh rothar rugadh siopa smaoineamh staidéar tabharfaidh teilifís tobac traochta tuirse
            uait éis úsáid cuma ár dá suas bán gol tart"],
        'LB' => [WritingSystem::Latin, 0.34, "a ech ass e an de se du dir en si dat wéi do huet hunn am net vun zu
            der um sinn den et eng mir wou ze hues wat fir op hu déi hien mat och méi gär datt gesinn ginn dass meng
            war kann mech vill hutt gëtt keng vu oder deng dem mam eppes hei ëmmer aus all sidd nach weess wéini
            haut hie awer bass mäi wunnen elo gouf dech vum gutt geet engem gesot goen scho iwwer alles kanns muer
            muss bei eis enger kënnt kee säin hätt firwat maachen dëst ee schaffen sech wärend däin mengs mengt mäin
            wien wëll froen liesen puer ewéi waren ganz dräi wann véier well duerch wunnt frou hoffen hëllefen midd
            gi besser säi zwou géint mussen kënne gesäit deem falsch merci komme brauch iwwerhaapt kënns lieft liest
            siwen traureg einfach kënnen dëse esou kommt dann verluer gestuerwen heescht liewen ugefaangen virun
            schafft sichen zéng braucht musst daf dout déng erausfannen fënnef maache mengem menger schwätzt schéin
            verstinn wouhi wunne wunns ësst dee dëser géif nëmmen obwuel ouni bis manner ënner kommen deen seng
            aarbecht bleift bleiwen bliwwen brauchs brudder d'kanner d'leit d'zäit deeg deenen dofir doheem dohin
            doud dowéinst däerf däerfen däerfs däint dësem dësen eisen eraus erof erëm fannen fro fréi frënd frëndin
            frënn gaangen gees gefall gefält gemaach gleewen gleews géifs géing gëschter hannert heem heiansdo
            heihin hiert hinnen hiren hirt huelen héieren héiers hëllef hëlleft hëlt iech iergendeen iwwerall joer
            kand kanner keen konnt kuck lauschter loosse loosst lues léif maach meedchen moien moies mäint méchs
            natierlech neierens niemols niewent nuecht näischt néierens owes papp prett richteg saach saachen schonn
            schwätz schwëster seet soen spéit stonn sécher séier verstees verstoen vläicht vläit waart wannechgelift
            wee weessen weesst wieren wierklech wiers wouer wousst wäert wäerten mee hir gitt kennen direkt nom also
            bal egal erop haten hatt hätten beim sollten ware allem bekannt"],
        'FO' => [WritingSystem::Latin, 0.35, "er eg í ikki at tað har á hann fyri tú við til ein um og hevur eitt
            var meg hon so sum hvat av hvussu hevði hetta her vil vit eru teg hava tær mær nógv ella sera kann havi
            tey vera dag fer seg eisini hansara nær síggja hvar mín kona visti eri verið fara eingin bara fór tann
            eftir hví ongantíð skuldi veit verður haldi nátt okkum sært veruliga hatta út frá upp enn aftur tygum
            koma alt hjálp gott hana frið morgin ið sær varð vóru gera ert søgdu eita fegin foreldur glað knappliga
            lívið segði einum fekk nú hjá meira saman pengar millum tí teir best drekka vilja teimum uttan heima inn
            verða úr býr kemur fleiri hesum kanska kunnu hjálpa sá eina einki onnur væl øll heldur taka fáa vanliga
            allari aloftast altso altíð beiggi beinanvegin bilin blivin blíva bráðliga burtur burturi byrsa bíðaði
            bíðið deyð deyður dreingir dreingur elski fyrigev fyrigevið færri genta gentan gerur geva gevið gingið
            gjørdi gjørt gloym gloymt harinni harra hennara heruppi hesar hesari hesi hesin hoyr hoyra hoyri hurð
            hvatfyri hvussuleiðis hvør hvørja hvørjum júst konufólk kundu kvøld latið latum leyp loyg loygur
            løgregla løtu mamman mannfólk minnist mugu mátti máttu nakar nakað nakran nettupp okkara onkran onkur
            pápi pápin ræddur rætt ræðist rólig róliga sannleikin sigi sjálvandi skeivt skeyt skilji skjóta skjótt
            skuldu slepp sleppa sovorðið steðga stillur stiðga svanga sæð teirra tigið troyta troyttur trúgva trúði
            tykkara tykkum tíverri tíð upplat verri vildu vápn álvara álvaratos ókey óttast góður eini minni ofta
            vita mál niður ár yvir øðrum heilt enda annað lesa áðrenn fram allan allar annar betri fyrr fær ganga
            ger komin kundi tit tín høvdu vórðu næstan nógvar sítt øllum beint fýra longu longur sjálvt summi síni
            tvey øðrvísi aðrar gevur havt onkrum siga seta bann"],
        'MT' => [WritingSystem::Latin, 0.35, "is ma il l li min se in kien u ta hija dan fil dejjem jien jrid jista
            huwa tas fuq hemm hi din hu kif tiegħu dak ħafna dawn tal it s meta issa huma għandi jekk minn d qed
            għaliex kont xi mhux imma hawn fejn għal xogħol dar jaf kollox ftit bil mill lil qatt tajjeb waħdu qabel
            biex għandha id kienet aħna aktar ukoll grazzi trid immur tista ikun wara jgħid tkun jew int pprova
            kienu ngħid kull ħaġa ejja tagħmel ħadd mar għax oħra karozza jħobb affarijiet naħseb ħalli filgħodu
            miegħek għandu lill dik però malajr hawnhekk r biss wieħed bieb tiegħi ara hekk xejn kemm kważi jara
            sena imur joqgħod inti iva nies fl imbagħad daħal iżda mal tajba jagħmel bżonn dawk għandna kulħadd
            tagħna wkoll jiena jiġi baqa naqbel għall għalfejn jitkellem sab jipprova ix flus mela iskola jisma
            jċempel kappell liedna m'iniex paul titkellem xtrajt jkun fit kbira bejn bħal f'dan għandek irid tagħhom
            x'inhu żgur qiegħed tnejn żewġ allura taf isir faċli jistax nixtieq jaħdem madwar wasal forsi għandhom
            jkunu taħt bħala qal kelma skużani ridt iż tad għadu hemmhekk nista tgħid każ jaqra jgħin jilgħab jimxi
            jkolli kċina lingwa merħba miżżewweġ saqsieni tidħol tipprova tħobb ħabbat ħaj ħasel anke nagħmlu dwar
            ewwel għalhekk aħjar kbir konna mhix tfal ġie jiġifieri kollha kollu llum iktar istess diġà minnu nifhem
            pulizija aħħar fatt importanti mara kelli kellna raġel tagħha rridu waħda x'inhi żmien bit għamel intom
            irrid kellu tiegħek veru lanqas persuni qegħdin ġew lit nesa fis ieħor jiġri jiġu liema daqshekk għada
            għaliha qalet ħażin bis x triq ħin tim seba illum problema b'hekk barra irridu lejn mistoqsija oħrajn
            pajjiż saret snin tiġi naf għamilt jkollu nemmen agħar agħtini araha b' b'xi bint dalgħodu ejjew f'
            fuqek għadek għadni għajnuna għaldaqstant sar tard tat problemi dritt droga tara rapport darba kontra
            seta"],
        'EO' => [WritingSystem::Latin, 0.40, "da la estas mi de li min se el ne vi ni en ĉu al ŝi ke tio per ĉi por
            tiu havas tion povas kaj estis sin pli volas kiel jam kion kiu kia pri ili mia scias sen via kiam kun ĝi
            diris lin fari tiun kial vin devas tre oni plej kio sur bone esti neniam tie tiel ankoraŭ pro lia ĉiam
            kiom kie antaŭ nur hodiaŭ sed faris ŝin kiun neniu havis iri ankaŭ sia nun faras aŭ morto ĝin ĉiu ĝis
            ilin miaj jen iris ĉio patro ŝatas iam bonvolu sian iom tiuj ĉion ŝia morgaŭ volis multe iu hieraŭ estos
            ĉar unu povis ĉiuj ol estu viaj vian venis iras post nia patrino inter kontraŭ tuj mono nin homo vere
            diru ion tempo plu amiko mian tro bezonas vidis viro ĉe kredas hejme aŭto homoj nenio tute pensas paroli
            dum veni parolas hejmen tiom diras knabo devis eĉ infano nenion ajn tia multaj sub tiam granda loĝas
            bona jes laŭ dankon eble siajn amas estus sciis helpi povus okazis mem infanoj faru konas tra deziras
            monon diri tri trovis rapide pordo opinias ŝajnas rajtas devus kiuj bonan viajn ŝatus amo horo nokto
            vivo preskaŭ aĉetis sufiĉe aspektas siaj jaroj ilia malbone mateno mortinta pardonu polico tial ĉie ĝia
            aŭdis baldaŭ iru alian komprenas tempon ofte laboras miajn manĝi mortis tago laboro aŭton tien iros
            venos lian samio scipovas novan faros domo sentas unua petas vidi gepatroj multajn donis ekzistas tutan
            sola doni denove frue liaj vespere vivas esperas apud venu tuta amikoj pensis venas domon eblas kelkajn
            provis antaŭe lasu parolis ĉiujn nova afero aĉeti kelkaj necesas dek petis akvo kapablas tagon alvenis
            kredis timas ĵus ambaŭ lerni perdis scii super forgesis frato kato bela plaĉas kvin manĝis volus povos
            grandan trovi rigardis okazas alia longe fini hej ie kies lavi sano same metu certe juna ulo bele alte
            oro"],
        'NN' => [WritingSystem::Latin, 0.37, "i er eg de ikkje min det at ei som vi du har han me på ha til ein den
            og var om eit ho for meg med kva so kan å av deg sin her vil dei så vart kjem son vera kven dag ut seg
            noko skulle frå mykje kom kvifor må tre kvar skal tak veldig oss berre hadde gjer likar alle dette veit
            over gå henne sjå når aldri godt opp ingen bra gjekk enn nokon gjera elskar ville kunne mitt bli alt
            dykk drepa drepe faen far mamma mor pappa takk unnskyld såg korleis får blir bur treng meir mine heim
            etter denne igjen snakkar ned litt alltid gjorde då før heime hans mange sitt snakka ingenting sine ditt
            blei går nok tok trur gjort mus nokre seier dine heile fekk måtte dykkar laga vis mann morgon saman også
            desse høg pengar burde hennar vegen tilbake under slo utan folk hatar vore verkeleg åt år blitt lyst
            bilen gong hata held inn ver verta betre ting dokker seia trudde få vår tek eller korfor sidan vanskeleg
            hjelp kanskje god drikk ligg slutt høfleg venta skjedde spelar hus gjev slutta læra glad spela vondt
            problem enno gamal synest sett taka lat tid vårt huset feil mot allereie hjelpa sjølv bør byen deira hjå
            høyra vorte kjøpte fødd ofte lenge bror døydde unna vert andre lærer rommet natt nesten neste prata
            elska livet altfor heiter høgt imponert nydeleg skulen svensk søv verda lett vita kjenner politiet jobb
            stor augo fleire frakk gøym kattar kjærasten kjøpa klatra minutt mogleg ogso åleine lag langt sagt
            visste land lenger sant står borna brillene finst paraplyen regna timar vorten ganske døra mellom heilt
            slå ferdig klar ny lesa første nye attende brua delfinar drap fortalde gløymt protesterte skreiv fort
            forstår snill verkar fram kveld rett liv bak bilar dotter fyr hallo hatt kaka syster sånn sånt lærte
            same lære"],
        'LA' => [WritingSystem::Latin, 0.22, "te a est es non de se in si me mihi et per sunt quid deus ad hoc sum
            ubi estis tibi esse hic cur eum habet cum quod haec qui ea erat mea ut quis nihil mane id eam ego quam
            meum nunc ex omnes pater domum volo sua dixit semper pro potest meus habeo quae omnia possum sumus tam
            quem hodie nemo quando nos sed res domus nobis mater quaeso tuum nescio scio tuus vult illud etiam fuit
            tua eis mamma fac ire valde eius iam quomodo edo quot ille saepe aliquid numquam bene cras video estne
            placet ab puella potes opus tantum quia venit puer ante sine amicus post illa multum quoque suum inter
            nisi erit atque gratias pecunia homo fecit nonne facere num habes sit noli annos neque vis nec nomen
            nulla mala filius nolo liber quo homines meam loqui vos pecuniam puto dum licet amor veni ac vobis sibi
            natus eos filia solum nimis eram heri sub mense aliquis magister domi noster habitat bona tempus nunquam
            ipse tres dicit libenter magna edit pulchra malo bonum hac visne ita loquitur frater facit scis omnibus
            ibi dic hanc huius meae anno satis videtur lingua sol erant placent quin litteras emere scisne suam nata
            idem ecce femina habent mecum x aut meo pueri urbe aeque dedit prope multa verum amo habesne tuam illum
            canere mei adhuc emit mortuus videre duo sim facio nox suus tum tunc vester bonus multi nesciebam scit
            uxor dies cuius hunc novum tecum male licetne locutus malum parentes habemus habere mensam posse diu
            liberos magis potesne domo bibit faciendum legere soror telephonum verbum modo vidi terra sola dicere
            fore panem scire velim vita discere ioannes loquor nondum scripsit unum canes cibus factus magnus
            quattuor amat apud esset flumen nocte cenam constat docuit verba nova fui raro esne cui spero super
            amici anni alia nostra alis dico duas iste tui libri certe dormit"],
        'BR' => [WritingSystem::Latin, 0.42, "te a e da an on er ma o ar he ez se az eo na ne ket en ta dit ur em
            eus zo me al un va pa am ha den gant ho ti hi deus pe hon din evit mat hag emañ met oa vez amañ war
            gwelloc'h bet peus re n'eo c'hoant ra ran mañ dont petra plij mont tre anezhañ ober pelec'h eñ all
            prenet graet out evel int vara hennezh n'eus mar dezhañ ul ebet kalz oc'h oan penaos deoc'h hini vo
            gwelet gêr gantañ c'hoazh lavaret oh vale bennak holl chom ac'hanon rez arc'hant diwar fall gouzout d'ar
            emaon anezhi deomp mamm rin bremañ deuet dezhi bez ganit netra noz unan amzer ganin hep debret tomm
            prenañ n'em piv benn bezañ daoust komz rae dre goude mintin pebezh reiñ tan neb aet kozh aze gav ken
            marv perak warc'hoazh dour eur nor sot tad pet kavout kenañ plijout tamm bepred lavar plac'h trugarez
            d'an daou eget ganti raen dra kavet pep teus bihan rit bugale hepken n'on paotr pegoulz evet teir bras
            ganeoc'h ouzh blij vat d'ober ezhomm hanter evelkent lec'h peseurt ac'hanout nebeut eno atav paouez buan
            dud evañ kaoc'h reas vont c'harr kement klevet maez nemet pell pezh sikour walc'h c'hwi hiziv ivez
            mignon polis anv c'hoari emaout gwir kuit tremen dro alies ganto gortoz muioc'h seurt gar gallout nann
            tra tri amann c'hwek demat deuit diaoul ec'h emaoc'h ganeomp hemañ klask raok traoù tud zi bep emaint
            forzh gast gazh gozh laosk raio ro saozneg tont yezh naf betek bez' bugel c'hell dezho digarez dija gand
            gouzon honnezh karr marteze omp ouzon boa diouzhtu div fellout felpenn gomz kaout kollet kousket
            labourat nevez oas ouelañ ray revr tost bed ret pere c'hwezh dec'h deiz diouzh etre fourmaj gambr gavan
            kemeret tard doa hey pad salud hir hor dek seul peur red anat dad fell ger gra morse yun"],
        'HT' => [WritingSystem::Latin, 0.42, "te a la an sa mwen yon non ki li se di ou w yo nan pa pou ak kote
            renmen ye nou epi maten fè pale gen poukisa bon tout m sou pi vin ap wè frè kapab gason kijan konbyen
            papa ale moun oswa anpil avèk lè lòt menm dwe kèk vale tou pat tankou aprann sanble fèt pè konprann plis
            bonjou fanm lanmò depi lan pral genyen toujou kay konnen travay machin chak dlo rele pandan bagay pase
            san pran rete bay jwenn paske vle youn aprè gwo panse premye apre deja byen alèkile anba ankò annou
            anvan anyen bezwen bondye bwè cheri chita dakò demen desann dokte dwat dòmi ede ekskize eskize fèmen
            gade janm jiska jodi jwe kache kanmarad kase kilè kisa konn konnenn konsa kouche kounye kounyea koupab
            kouri koute kriye kwaze kwè kòman lajan lakay lannwit lapè lonje louvri madanm manman manti medam mete
            mezanmi mouri mèsi mèsye mèt nenpòt nonplis nèg nòmal padon pitit pitye plezi pyè pèdi pèsonn pòt rache
            reponn repoze reziyen santi sanzatann sere sezi silans sispann sonje syèl sè sèlman talè tanpri tonbe
            toutswit touye twonpe twòp tye verite vre vrèman wete wont yè zafè zam zanmi èske avan mwa pati souvan
            sòti pwoblèm rive tèt liv bal chache fini lavi piti rich tande jan kòm kòmanse timoun eseye sèl pèmèt fò
            pote telefòn twa vòl antre blese dènye fanmi okenn posib prèske asire fon fwa fòs gè kenbe ladanl lwen
            mwens viv bò donk fòm kous laj lapolis latè nò pwen rakonte tonm tounen twouve anndan aswè chanje chwazi
            chèf dabò daprè devan deyò kout kraze kò lwès mande pafwa pami panche petèt rapò resevwa reyèl règ swa
            sèn vizit vizite voye èd èdtan òf kontak abite akizasyon aksesib aktivite alò alòske anrejistre antoure
            antye arete ase bann lò vize"],
        'BE' => [WritingSystem::Cyrillic, 0.21, "да я не у гэта ў на ты ён што яна калі вы за мяне з мне і яго мы
            вельмі цябе як табе яе ёсць ці яны пра бы гэты бо няма дзе са каб чаму так быў ведаю сёння вам толькі
            яшчэ ад ніколі трэба было хачу вас б а тут будзе мая гэтага была нічога хто іх ласка магу яму мой
            заўсёды нас зрабіць усё але ёй ім для добра па былі можа зараз таксама думаю людзі мама дома больш быць
            сказаў ведаеш можаш гэтая цяпер заўтра ужо чалавек нам рабіць там маё хочаш падабаецца шмат ніхто й мае
            вось нешта праз твая ўсё таму можна куды буду усе без свой грошы дзякуй сказала дзень ўжо гэтым люблю
            сваю твой чаго ведае самі ні учора болей будзеш дзверы колькі маці павінен хіба давай кажы машына ну
            гэтай чым адзін пад ваш жыве зрабіў любіць дзеці здарылася сапраўды час гэту тое ўсе ноч бачыў месяц
            проста хацеў ісці ж раз крыху сказаць тры хацела маю сябе хутка дадому сябар нават раней сваёй таго ніж
            такое які жыццё прыйшоў наш бацька гэтую хоча часта яно ідзі ўчора амаль гэтыя здаецца кожны людзей сабе
            сваім кажа зрабіла маеш небудзь табой два пайшлі робіш хлопец сад бачыла гадоў дагэтуль добры жыцця зноў
            месца пакуль цяжка якую ідзе дрэнна жа нехта павінны паліцыя потым прабач прабачце пры раніца год мог
            вялікі есці жыву жыць ня пытанне свеце скажы сказалі часам імя аб грошай добрая жонка зусім майго
            навошта некалькі новы сваіх якая якое мной часу адкуль адна ведаць ведаў забіла пасля працу працуе разам
            свае сваё спадзяюся сябра такі дом англійску апошні ведаеце веру гаворыць глядзі горад горадзе дзесяць
            думаеш лепей любіш ля магчыма маёй мовы могуць паглядзі патрэбны перад плаваць праўда разумею сабаку
            свайго супраць тады цалаваў яблык якога работу аўтобус тым над або бачу мушу справа стой тая такая ваша"],
        'KK' => [WritingSystem::Cyrillic, 0.14, "ба не мен ол бұл бар сіз жоқ менің мені біз маған жақсы керек емес
            оның бір деп өте болды олар оны сен туралы бүгін оған үшін келеді ма бе қандай еді ертең кетті ме көп
            болады екі жатыр осы біздің бас сенің сізге ғана және мұнда сіздің қалай де бола қайда адам барлық ешкім
            кім неге сені жұмыс үй бізге саған сізді әлі болған екен келді тұр қанша айтты ешқашан әйел па білмеймін
            бірақ егер кейін кеше мүмкін өз болмайды бұрын ештеңе тағы қазір қашан үйге жерде күн болса бәрі дұрыс
            емеспін мұндай тек деген күні адамдар жаңа келе көремін енді отыр пе сияқты алмаймын болып келмейді
            қалды ақша берді білемін бәрін жүр оларға істеп қыз әрқашан ең менде мұны нәрсе үш тұрады шықты айтқан
            барамын барлығы дейін келдім рахмет шын өзі бастады уақыт қол үлкен бала аламын болсын ел жауап сағат ит
            берген сатып алды едім жақын жылы көрдім соңғы қатты әр полиция айтамын барасың болар бізді досым кеттік
            кешке ойладым ойлаймын рас өтінемін жыл жазып аласыз басқа ерте жалғыз кезде көреді сегіз тамақ туған
            тұрамын уақытта қай қиын жеп кеткен ден айт алдым алдында сол келген балалар бойы болыңыз бос білесіз
            бірге екенін есікті келмеді кешкі көптеген мұның осында оң пен рет суық таң қуаныштымын үйде ұнайды
            әдемі өмір аты соң төрт ой машина адамның алғашқы анам атым ауырады бастап бердім бес боламын болатын
            болмады болуы бізде біреу бірінші дос есік жас жаста жек жиі келесі келсе келіп келіңіз кімге кірді күте
            көлік көрдің немесе одан ойымша оларды олардың отырмын сайын сонда сондай сондықтан тоғыз шынымен шығар
            істеу қайырлы қалаймын қарай қараңыз қарсы қойды қызым құдай үйдің ұзақ өтірік жер тез айттым ер жаман
            атыңды барып айттың айтшы алайық анау аға бауырым беремін берші боламыз боласың болмаса болсаң болыпты
            білесің бірнәрсе бұдан бәлкім деді дедім дейді десең айтып тең көз тым барды жерге апа артында ата назар"],
        'KY' => [WritingSystem::Cyrillic, 0.19, "да бул ал мен менен эле бир жок эмес анын бар үчүн эмне алар жакшы
            биз болгон эч ага аны жатат эки керек азыр менин бирок деп гана сен кандай нерсе болот болчу канча сага
            жана дагы алып биздин ким келет турат эмесмин деди алардын сиз бүгүн чейин көп акча мага мүмкүн мени
            болду кийин эми жөнүндө ошол качан киши чоң көрөм үйдө кайда туура абдан бардык боюнча сенин адам болсо
            турмушка муну эмнеге үй келди аларга эң ошондуктан болуп экен ошентип айтты кылган үч сыяктуу мындай өзү
            болбойт ар баары же калган дейт кантип чыккан иш өз жатам келип жерде келбейт болом келдиң сизге сизди
            сиздин эжем албайм анткени милиция сени азырынча деген ушул бер адамдар жооп жакка башка учурда кайсы
            жолу аларды салам каза жебедик бизге аял кол тууралуу өтө бизде андан каршы ушундай телефон чыкты алган
            мамиле ойлоп жалгыз анан кыз кылып кимге туулган жөн аркылуу жакта жол барбы дүйнөдө жалкоо сүрөттө
            эмнени эрте үйлөнгөн баарын элек болушу жазган силер өтүп анда турган бизди дайыма ошондой аябай дээрлик
            саат чет деле жердин жылга бала жашайт көрүп өттү ишеним койду берген сатып алабыз жаап кош алды айткан
            берип отурат жасаган маанилүү ордуна созулат буга жатышат полиция жыл жазып берди акыл албайсың алтыдан
            алфавити апама арстан балык баратам бериңиз бийик бурдж бөлмөдө василий жамгыр жаныбарлар жаңылыктарды
            ичтим карта кат келишим китепканада кылды көздөрүн көр көрөсүңбү пайдалуу сатылбайт сурооңузга сүйлөйт
            татоэбага томдун түшүндүрө төлөй уйкуда уланта уруксат учуп чай чыкканмын ыраак ыракмат ырдын эрежени
            үйдөмүн үйлөнгөнмүн үйлөндүм үйрөндүңөр үйүм үмүт үстүндө өзүңдү калды ичинде жаткан ош жеп кеткен
            айтымында жаңы жогорку андай кылам нерсени алдым алдында келген балдар экенин баш бардыгы жардам аты соң
            төрт алуу берет жатабыз катары албетте кетип кетти эркек өзүм машина биринчи башкы жеке ишин мамлекеттик
            экинчи жер тез булар беш айттым жаман албай арыз кабыл атыңды барып бери иши айтып тең көз бири барды
            жерге эл алам апа артында ата барам кара кимдир"],
        'TG' => [WritingSystem::Cyrillic, 0.24, "ман аст ба дар аз ки ин то он ва ту дӯст шумо дорад маро ҳам омадед
            ҳастам ӯ туро имрӯз як онҳо номи омадӣ мо хеле бо хайр аммо барои медонам агар ду нест бошад дирӯз дорам
            куҷост субҳ хона зиндагӣ бояд шуд одам мекунад чӣ медорам чанд кӣ мекунӣ модар надорам мумкин ҳар ё
            надорад буд оё хуб акнун яке баъд шуморо раҳмат шаб доред мезанӣ шӯхӣ бародар биё дорӣ кардам куҷо
            лутфан чиз нав худо доранд чист гап метавонад мешавад панҷ бубахш зебост намедорӣ сипос ҳафт даст вақт
            кард пас меравад ҷо танҳо бош карда оғоз рӯзи ҷаҳон мекунед ҳангоми ном чор онро об дигар шаш ҳастанд
            кардани вай худ бале бубин дили дӯсти зиндагии инро кист медорӣ набошад нон нуҳ оҳиста таб туст шукр ёд
            ҳашт ҷаҳони бисёр гуна ақл карданд худро қарор мекунанд кардан ҳама сол метавонанд ҳамчун зеро охир беш
            шуда буданд кӯдакон нигоҳ шудан ҳеҷ алейкум ассалом бад бигӯ бидеҳ бин бинед биёед болои бошам бошанд
            бошӣ бубахшед будам будӣ гир гирам гиред гуфт гуфтам гӯед гӯй гӯшт дарун деҳ дигарон дид дидам дидӣ
            диҳам диҳед дорем доштам доштӣ дуруст дуруғ духтар духтарам зани зудтар инҷо истед кай кардӣ касе касеро
            кушт куштанд кӯдак макун мебахшӣ мебинам мебинӣ мегӯяд мегӯям мегӯӣ медиҳам медонӣ мекунам меояд меоям
            меоӣ меравам мераваму меравӣ метавонам метавонӣ мефаҳмам мехоҳад мехоҳам мехоҳем мехоҳӣ мешавам мешавӣ
            мешунавам милиса моро мурд нагуфтам надошт надоштам назди накардам накун намебинам намедонам наметавонам
            намефаҳмам намехоҳам наомад наравед нахоҳам нашав нестам нестанд нестӣ нишин нодуруст омадам онҷо
            оҳистатар падар пеш пеши писар писарам рав равам равед равем равӣ рафиқ рафиқам рафт рафтан ростӣ
            тавонам таги туфанг фавран фардо фаҳмидам хез хел хоб хон хонум хоҳам хоҳар худам худамон худат худаш
            чаро чизе чизро шавҳар шояд шунидам ҳамааш ҳанӯз ҳаст ҳатман ҳеҷкас ҳоло ҷаноб ӯро вуҷуд низ омад рост
            аввал баъзан назар ҳатто лозим пайдо қабул ҳаёт вақти фикр"],
        'UZ_CYRL' => [WritingSystem::Cyrillic, 0.31, "бу бор мен у менинг бир эди эмас керак ва билан бўлади кеча
            нима учун қизим қил эмасман ҳам қаерда биз бугун ҳеч яхши денгизда диққат марта йўқ бўлиб менга деб жуда
            бўлди сен уни кўп ҳамма банд камтар ороллар ташқарига уринчоқ уч чиқмоқчи шартаки қилинг қилинглар бо
            аммо нарса ким қандай нега ерда деди сенга унинг сиз бундай агар ана шу фақат борми албатта мени уй ёмон
            қачон киши аёл қилди а эртага о кейин бола одам бўлса кетди жавоб балки ко илтимос устида ҳозир тўғри
            сизга олиб эса уйга бўлган келди мумкин экан улар ҳар сенинг шундай ё пул унга салом буни эшикни ҳақида
            бошқа хоҳлайман кўраман ўз олдин қайси чунки раҳмат иш бизнинг айтди соат қанча худо болалар отам бунақа
            сени айтаман энди олди бер кел қаерга иссиқ бунчалик бораман ишлайман истайсан қиляпсан икки қилиш бироқ
            гап ўзи сотиб барча бундан катта бўлмайди янги бошлади қийин бизга эдим олиш телефон ёрдам қилади ёки
            ўтган йил келдим вақт ота келади бирор ҳали давом бош биласанми узр ўқиш деган бордим нимага ўқитувчи
            одамлар бўлишни келмайман хонада ўласан қолди ажойиб ҳаракат об ит мендан каби бунинг тўрт бизни овоз
            қила аслида қилиб айтиб ушбу кун нимани кутиб лекин ақл битта бутун оқ берди бердим жойда эрта совуқ
            эмасми баланд кимни оз яшайди ёмғир ўйлайман ака бирон мана аҳволи бунга бўласан кейинги бориш ишим
            қоласан майлими оласан олмайман уйим ухлаяпти яшайман бирга қарор билмоқчиман ейсан нечи оламанми
            оласанми тугатишим хоҳлайсан хоҳлайсиз ёқтирмайман ўқияпти биламан олган айт берган ўйлаб ку борди
            келган бўлмаган дедим эдик ой аёллар этди машина ўша биринчи ботир тез бериш булар беш келиб биров акам
            бугундан сизни қиламиз айни билмадим дейди доим олдида неча айтган айтдим айтинг айтмоқчи аллақачон
            аҳмоқ бераман беринг билар биласан биласиз билишим билмайман билсанг боринг бормисан бўламан бўларди
            бўлинг бўлиш бўпти вақтим гапир гапирма бери иши бири эл алам ир кимдир омад рост аввал баъзан ҳатто
            лозим пайдо қабул ҳаёт вақти фикр"],
        'UR' => [WritingSystem::Arabic, 0.49, "ہے میں کے کی سے کا کو نہیں نے اس ہیں و وہ کیا ہو ہوں کہ یہ اور ایک
            مجھے آپ کر تھا بھی تم بہت رہا نہ ہم گیا تو پر ہی ان اپنی کچھ گا کوئی میرے اپنے تھی میری سب تھے لیے سکتا
            اسے اب رہے کرنا رہی دیا تک کرتا گے گئی ہر دی زیادہ سکتے گی کیوں دوست میرا ساتھ جب آج یہاں کرتے ابھی گھر
            پھر تمہیں کل بارے گئے گاڑی جو لیکن کرو دے کہا ہمیں صرف چاہتا پہ دو کم اچھا رات چاہیے کون ٹھیک جانا مت
            آیا بات کیسے پتہ ہوا کرنے چیز پسند ہوگا وہاں بعد اگر اپنا ہماری کہاں خدا قتل ہمارے فکر ہوتا جا پہلے
            انہیں اچھی کام یا چاہتے تمہارا بھائی بچے جائے اللہ دل ہوئے بغیر مگر خود کسی کبھی لے لوگ پاس آ پیسے جس کب
            طرح کرتی لڑکی جی صبح جاتا زندگی مجھ خیال کس سکتی دن لیا تمہارے پیش لگا ہوئی ہوتی نا ہونے وقت مرد معلوم
            بڑی کرے بے لئے اسی شکریہ کافی تین بار ضرورت مدد دروازہ مہربانی لوگوں جانتا ہوتے سال بد بہن ماں نام آئے
            جلدی لگتا ہونا شب کریں لگ لو انہوں جانے ایسا دنیا دیکھا چاہتی اُس چل رہتا کہیں ہاں جاتی کھانا عمر دونوں
            تمھیں رہ واپس سوچ بند ختم اتنا والے جہاں شروع بڑا جیسے ہمیشہ ہوگی غلط کیونکہ صحیح تب بی باہر ایسے فون
            مادری تمام حاصل جواب وجہ یہی ملا یقین کروں دیکھ بس چھوڑ صاحب خوش ہاتھ خوبصورت پہنچ آگے نظر آنا جاتے آتا
            پانچ طرف اتنے کوشش یاد اوپر پہلی تمہاری بن والی ایسی ہمارا سی زیر دوسرے پتا لی حال استعمال ہفتے سارے
            فیصلہ سمجھ یے بہتر نئی انتظار جن رکھتا فرانسیسی بال کھانے پانی دیتا شہر بجے خاندان پورا دس دوبارہ سامنے
            زندہ آخر پیچھے دیر افسوس بالکل سر قرار سفر پیدا دور حقیقت کوئ امید شاید ترین اتفاق چند طور شخص کمی غم
            آدمی درد"],
        'PS' => [WritingSystem::Arabic, 0.35, "د په ته زه ده به کې او چې نه تاسو دي سره که کولی هغه څه یو کوي کور يې
            دا لپاره پر هو ما لرم مه ایا دې شم وي نن ښه غواړم لري یې زما یوه چه دی ولې ستاسو دى تر له يو هم کوم يم
            کړه مې موږ بل مور پلار ماشوم څنګه کم څخه چي کړئ یم مخ هیڅ يا اړه تا بخښنه خو ډیر کړي الله بابا مات خپل
            کړ کړم دده چوک یا هر ويل يوه مگر سي لرئ ستا وو کوې ورځ کار خداى راکړئ شو غواړي مو وه نو اوس دوه شوې مړ
            خپله وايي زموږ مننه څومره بد ځان بې کولو کوه دلته سهار شپه غواړئ لاړ لرې هلته وروسته وخت ښار لاس مرسته
            کېږي ستونزه غواړې ميړه نشم وینې ټول ځي ځینې څوک چا ډوډۍ شوی بس اړتیا دنيا زړه ومومئ پوښتنه څو کومه کړې
            سوه لیدو وکړئ وکړم راځي شي غوږ هغې ورکړه وکړو وې پیسې ځم چیرته ډاکټر یاست انتظار خبرې غوره لکه نوي ورکوي
            ولي وکړه ټوله ژر منه اورم اوري اورې اورېدلی باندې بهر بیرته بېرته تاسې ترڅو تلل تللی تېښته خدایه خلک
            خلکو خور داسې دروازه دغه دننه دوی راشئ راشه راغلل راغلم راغلی راغلې راغی راځه راکړه راکړې رښتیا زویه سبا
            سمدستي سمه سړی شاته شته شوه غلی غواړو لاندې لاړه لور لورې لږ لیدلی ماشومان ماشومانو مخکې ملګری مهرباني
            مورې میرمن مېړه ناسمه نجلۍ نشته نشي نشې هغوی هلک هلکانو هماغه همدا همداسې همدغه هوکې هیله هېڅ وئ واخلم
            واخله وایم وایي وتښته ودریږه ودرېږه ورور وروره ورکړل ورکړم ورکړی وسله ولاړ ولیدل وم ونیسه وواژه ووایه
            ووژل ووژني وویل وژلی وګوره وینم ویني پرون پرېږدئ پرېږده پلاره پورته پوهیږم پوهېږم پوهېږې ځئ ځه ځکه ځې
            څنګ چېرې ډېر ښاغلی ښځه ښځې کورته کولای کوو کښې ګران ګرانه ګورم ګوري ګورې البته بیا کوئ اجازه غم درد مرگ
            مال تلو وهي خوار بي قوي"],
        'KU_ARAB' => [WritingSystem::Arabic, 0.24, "لە بە بۆ و کە ئەو زۆر من نییە بوو ئەوە ئەم هەیە لەگەڵ هەموو دا
            تۆ با کرد بکەم دەبێت دەکات ئەمە چی چەند ئێستا ئێمە بێت دەکەم هیچ کەس بۆچی هەر شتێک چۆن خۆی ئەگەر ئێوە
            باش لێرە دوو بەڵام هێشتا پێ گوتی تکایە تر ئەوان کاتێک نەبوو یان بووم پێم دەکەیت یەک دەزانم بوون کێ
            دەتوانیت ئەمڕۆ چییە لێ باشە لەسەر دوێنێ کەسێک دەمەوێت ئەوەی شەو بکە ناتوانم ماڵەوە دەتەوێت دەتوانم خۆم
            بکات تەنها نازانم پێش وایە کردم وەک پێویستە تەنیا دەیەوێت دوای بکەیت تا سێ سەر کەی کردووە کام یا دەڵێت
            بڵێ قسە لەو هەندێک هات بووە دەکەن پێی دەزانیت خۆت لەم وا دەوێت دەتوانێت شت بکەین چ بەسەر کار باسی شتێکی
            دایک خۆش ماڵ لەوێ ئایا تەواو کەم بێ چوو هەرگیز دەکرد منی پۆلیس هەبوو هەمیشە جار چونکە نە وەرە زیاتر دەست
            نا داوای حەزم مرد نیم پێت نامەوێت ناوی وانییە ئەوەندە دەستی بکەن بەڕاستی ناکات کوێ دەبێ ساڵ خراپ خەڵکی
            کارە ھەیە دروست پارە بدە زوو لەبەر خۆشە منە خەڵک لای پێشتر کاتی یەکەم حەز لێی بڵێم ڕۆژ بڕۆ ئێرە ی ساڵی
            بەیانی داری تۆی حەزی بەو هەروەها دەربارەی ڕۆژێک سبەی دەزانێت باوکم دەکەین کردنی دیکە خەریکی ڕۆژی بدەن
            پێویست ناو بم قەت سەردانی کات دەدات ناتوانێت هەمان بدەم بەبێ لەکوێ هەوڵ هەست پڕ گوتم باوکی هیوادارم
            ژیانی ڕووی ماڵی کڕی سوپاس دەڵێن ئەوەیە چیتر دواتر بیر داوە هەمووان قسەی مەکە بەرەو داهاتوو چووە کەسێکی
            ئەی خوا خەریکە بەر ئەوەم ئازاری باشترە فێری بوویت گوت لەوانەیە خوارد بن بەم سی گەورە بزانم چۆنە دەبم
            ناکەم ڕاست گەورەیە بدەیت باشتر باشترین دوور دەتوانن لەوە چەندە بدات نەکرد دایکم شار خۆیان نێو ژیان دەبوو
            دەژی پێکەوە یارمەتیی دەکرێت لەناو دەرەوە نازانێت کاری کەمێک بچمە لەکوێیە ئەوێ باس دیارە بیت دۆزییەوە
            هەبێت لەوەی جەزائیر مرۆڤ نوێ کردەوە کێیە زۆری یارمەتیم ئاو زۆرم مانگی کتێبە گوێ یەکێکە مانگ زیاد بینی
            خوار"],
        'MR' => [WritingSystem::Devanagari, 0.16, "आहे मी मला नाही का तू ते आहेत हे तुम्ही एक की काय तुला तो त्या
            त्यांना आम्ही तुम्हाला कर आपण माझ्या ती त्याला माहीत आहेस आणि हा या तिला करत कुठे केला करू माझी इथे केलं
            नाहीये होता काही किती ही माझा आहोत आहात खूप शकत आम्हाला तर असं घरी माझं नकोस काल केली नाहीत करतो तुझी आज
            होती हवं तिथे गेला घर होते आता फक्त काम झाला शकतो त्यांनी होतो कधी कोण कोणी कधीच होतं पण तुझ्या आला
            रात्री करा माझे त्याने जास्त त्याच्या काहीतरी तुझा मित्र उद्या एका तुमची त्याची करते पुन्हा सर्व झालं
            तुमचा आपल्या विकत असेल गाडी तुमच्या झाली सगळे दे परत मदत तिने गरज अजूनही करायला सामी तसं तिच्या जाऊ सगळं
            पैसे अभ्यास त्याचा आपल्याला नका नाव त्यांच्या कोणीही सकाळी सांगितलं सांग गेली काहीही आधी ठीक पाहिजे
            आवडतं अजून चांगला नवीन पाहिलं मुलगा व भरपूर जा येत तेव्हा म्हणून वेळ बाहेर मेरीला फोन तिची ना म्हणाला
            वडील सांगा आवडत दोन चांगली राहतो तीन माफ माझ्याकडे विचार आवडतात सर्वात मुलगी प्रयत्न तिचा नेहमीच आवडतो
            वाटतं कशी माणूस द्या करून नव्हतं भाऊ अतिशय असतात तुझं म्हणतात सामीने कसा लोकं जे आई गेले येते
            बॉस्टनमध्ये खरं बोलत बंद गेलो पुस्तकं मेरीने बोलू झाले कॉफी आपली खोटं वाजता टॉमची नको असतो त्यांची असतं
            दिलं काळजी जपानी प्रेम चहा त्याचं लागली आलं लग्न नंतर पाणी नव्हता मोठा आली कुत्रा बोलता कपडे घेतला शाळेत
            आवडते गोष्ट सुंदर करायचा जायचं कोणीतरी अगदी तुमचं सामीला भाषा त्याचे खोलीत बॉस्टनला बघितलं करायचं देऊ
            दररोज चालू कसं कोणत्या तुझे वर्ष आधीच वर्षी आपला खूपच टॉमच्या सुरू हवी उंच दुरुस्त टॉमकडे सुरुवात राहते
            करणार गेल्या जात तरी जरा दिवस करायची पुढच्या म्हणजे घेतलं आत शकते अ कदाचित करतात घेतली करेन जाऊन न येईल
            टॉमचा नाहीस सांगू कसे वाईट दिली मुलं उत्तर आपले खरच बघत असे आमचा किंवा चांगले जर जेव्हा थोडं दार देवा
            नेहमी पोलीस ये मध्ये विश्वास लाल हात राजधानी सेक्स तयार देश प्रश्न शहर किस खाली सत्य चला सही हवा अरे"],
        'NE' => [WritingSystem::Devanagari, 0.18, "म छ मलाई यो के छैन को धेरै गर्न मेरो हो थियो एक त्यो थाहा छु छन्
            उनी टमले र राम्रो तपाईं मैले ती कि हुन् लागि पनि चाहन्छु आफ्नो हामी हुन्छ ऊ थिए भयो तिमी तिम्रो कति
            सक्छु कृपया केही किन सबै मन तिमीलाई टमलाई गरेको भएको हुनुहुन्छ होइन त्यहाँ तर गर्छु सक्दिन हरेक यहाँ
            कुरा अहिले मात्र हुँ कहिल्यै थिएन पर्छ भने आज गरे घर गर्नुहोस् जान साथी तपाईंले काम तपाईलाई कहाँ कुनै मा
            हिजो लाग्छ छौ पहिले भए सधैं तपाई हाम्रो एउटा कुन टमको कसरी उनले कहिले फेरि भोलि सायद अब मेरीलाई वर्षको
            साँच्चै उसलाई छौं तपाईंलाई बिहान बुबा गाडी खान भन्दा पैसा भन्ने उनको कोही सक्छ हुनेछ अझै उसले खान्छु
            गर्ने छिन् गए धन्यवाद चाहिन्छ भन्यो यदि वा अर्को तिमीले त्यसो लाग्दैन हामीले हैन दिन उहाँ जस्तो ठूलो पटक
            मसँग राष्ट्रियता लागेको गर्छ गर्यो ढोका बाहिर सक्नुहुन्छ एक्लै चाहन्न पिउँछु ठीक आमा छैनन् तपाईंको
            हामीलाई निर्णय बारेमा भनेर भात नाम बिरामी बोस्टन पानी फोन नै फ्रान्सेली मद्दत तीन अलि सँग सकिन हुँदैन
            माफ आवश्यक कस्तो कार गर्नेछु छिमेकीहरू मेरीले यसलाई हुन कफी केहि खुसी नयाँ निकै बढी बियर शुभ सबैभन्दा
            हुँदा बच्चा खाना बस जे गरें घरमा तपाइँ तपाईको दुई परेको पर्दैन पर्यो भर्खरै राती लाग्यो सानो कसले केटी
            पछि भाइ यी राति हुनु समय आएको गएँ गर्नु जान्छु डाक्टर बन्न बस्छु मेरीको यस्तो रमाइलो लामो सुन्दर सोमबार
            जब अग्लो गर्दै चलाउन चिसो जन्मदिनको जस्तै टमसँग तपाईले थिएँ दिए देखिन्छ पक्का प्रयास मनपर्छ मान्छे मासु
            यसको लिन व्यक्ति शुभकामना श्रीमतीको सबैलाई उसको आफू किनभने जानु नराम्रो बाट भन भाषा अहिलेसम्म कसैले
            किताब किन्न कुकुर गाह्रो जना टमकी टाढा तिनीहरू नेपाल पर्खिरहेको पहिलो बताए भन्न भेट्न यति रात्रि व्यस्त
            संग हेर्न वर्ष जाने बजे ले अलिकति आँखा उ उहाँका करिब खोज्दै गर्नुहुन्छ घुम्न चिन्ता जति ठाउँ ठिक ढिलो
            तपाईंसँग त्यति थिइन् दिनमा दिनुहोस् देखि पिउन प्राय प्रेमिका पागल उनका पुलिस मध्ये विश्वास हात राजधानी
            जन्मदिन तयार याद देश प्रश्न शहर खाली गलत सत्य"],
        'YI' => [WritingSystem::Hebrew, 0.32, "איז אַ איך נישט האָט די דאָס דער מיר זיך זענען איר האָב ער בין קיין
            דו צו געווען אין וואָס פֿון מײַן מיט האָבן זי דעם און עס אַן אויף זיי אַז פֿאַר ווי זײַן קען ביסט זייער
            אַזוי כ מיך נאָך וויל גוט צי דײַן אַלע דאָ ס וועט אים ליב אָן אַלץ האָסט אײַער וועל וווּ נאָר ווער אונדז
            שוין גאָט דאַרף ווען בײַ ווייס זאָל וועלן געלט דיך טאַטע מאָל אונדזער ניט הײַנט געוואָרן זענט אויך הויז
            גאָרנישט זײַנען אָט א איצט קענען אויס עפּעס מער אָבער לעבן מאַמע דאָרט געהאַט מענטשן גיי געזאָגט באמת
            דיר אײַך רעדט ברודער מאַן רעדן זײַט מע וואָלט אַזאַ עסן פּאָליציי האט קינד זעט מאַכט פֿײַנט האב דאַנק
            ווילן זאָג אמת מענטש יאָ שלעכט וועלט זײַ אויפֿן האָסטו ביסטו ווילסט קענסט פֿונעם אַרבעט מײַנע איבער
            מאָרגן לאַנד וועגן רעד טאָן אויב ווייסט מיין געזען קיינער ווערן מען נישטאָ וווינט גלייב דרײַ היים אַרײַן
            וואס ווערט זאָגן לערנען הינט הער דאַרפֿן קינדער דאס עסט צום גייט געגעסן געטאָן לאָמיר נאָמען נאַכט
            געגעבן זען משפּחה קומט גערעכט זיכער מורא מיטן פֿיל פֿרוי שיין אז בעסער אָדער אונטער געוואָלט זון געקומען
            ערד פֿאַראַן געמאַכט הייסט וואַסער גלייבט הערט זיס טאָג טוט מאַכן קענט גוטער גיב חבֿר טויט יאָר אָפּ גיט
            גרויס זאָגט צײַט בי אַליין דײַנע גיין גענוג האַלט וויפֿל משוגע קום אַנטשולדיק אבער אונז אזוי אייך אלע
            אלץ ביטע ביי דא דאָרטן דארף דיין דעמאָלט האבן וואו ווייל ווײַל זאל זיין טיר יא ייִנגל מוז נאך נאר ניין
            עפעס פאַרוואָס פאר פארוואס פון פרייַנד ביסל גערעדט צוויי תּמיד איין העלפֿן וויכטיק געהערט טאַקע
            פֿאַרוואָס קומען קראַנק שטאָט אויטאָ געקויפֿט כּעס לערן לערנט נעכטן נעם פֿאָרן שווער מיד אַלט אַלעמען
            חבֿרים ליגן מאַשין אָרט גוטע געבוירן געפֿעלט דורך וויי זאָלסט ליבע צוריק בײַם געקענט דאָקטער מלחמה
            שטענדיק שיכּור אָפֿט אפֿשר גאַנצן געשען וווינען שלום אדוני אן היי סוף דרך בדרך בכלל בני ליד חן בחור טעם
            ים"],
        'MI' => [WritingSystem::Latin, 0.53, "te i a e o ki he ngā ko koe me ana ako kāore atu ka ia kei tēnei mahi
            haere au ai wā kua rātou mai mō tino ā nui ahau tērā tā mātou rā aha rua ake nā kia mōhio tōku wai āhua
            tō tētahi tāku tau noho pai tekau whare rawa tātou tonu rāua mea runga hiahia katoa mā ēnei hei taea mua
            hoki anō iti kōrero roto tāu taku tōna māua kē engari kai whakaaro anake pō ināianei tāna whā hoa rima
            rānei aroha matua ō wāhi pērā tae kite tikanga mate whai ētahi taha kore noa āwhina nei pane tata
            tamariki ehara whenua kotahi tōu hoko pēhea riri tāngata kaua nāku wahine whaea āhea moe nō kī
            whakatūria rangi kāinga ōna ahakoa tangata tuatahi hunga heoi reira whakaahua tokomaha pea āna āu hia
            tonoa whakamōhio rerekē muri waka mārama tika waenganui tū waea whakapono ingoa whawhai iho marama rau
            pakeke pōhēhē ātaahua mahue māra paingia wati āku tēnā take hīkoi whakamahi ērā tere nama rite tīmata
            nuinga neke tana reka anei anā aruaru arā aua auē haria haunga hauora hiahiatia hine hinga hoatu homai
            horihori hunaia inamata inanahi inu inā iwa katia kimihia koa koinei koinā konei konā kuia kāhore kāo
            kāti kōhuru kōhurutia kōpae kōrerohia kōrua kōtiro kūaha mahara matenga mehemea moana mutu māia māmā
            mātau mēnā mōhiotia mōku mōwai ngoikore nāna nāu nāwai nōnāhea otirā pakaru patua piki pirihi pirihimana
            pono pāhi pāpā pātai pātaia pēnei pīrangi pīrangitia pōuri pūtea rapu rapua raruraru rawe rori tahi
            taihoa tamaiti tamāhine tangohia tatari teina tiaki titiro toru tuahine tuakana tuhi tukua tungāne
            turaki tāne tāria tāua tūpato tūtaki tūturu urutomo waho waiho wareware waru wawe wehi whakaae whakahoki
            whakakāhore whakamutu whakamutua whakapai whakarite whakarongo whakatūwheratia whakautu whati whitu
            whāia whānau āe āpōpō ēnā ōku ōtirā puta raro heke huna kaha oti maha kupu oro aro marea"],
        'HE' => [WritingSystem::Hebrew, 0.17, "את לא אני זה הוא על לי אתה היא מה אין יש של היה כל רוצה הם לך שלי
            יותר יכול אל עם שלך לעשות צריך זאת אם לו יודע כמה אותי אותו שלו טוב להיות אותך למה דבר רק מי לנו חושב
            בבקשה פעם משהו כבר אתם הרבה הזה היום אבל עכשיו יכולה אנחנו אף אינני ללכת כאן שם עדיין איפה היו לפני פה
            תמיד אמר כך אותה אתמול מאוד האם עוד לה או בוא אנו הייתה יודעת הייתי זו שלנו נכון כמו קצת ממש עושה גם
            שהוא שלה כסף אחד מחר אוהב צריכה הביתה שום איש אחרי יהיה הזאת מאד חושבת נראה בית מתי בלי מישהו להם אולי
            שאני אותם איזה באמת בו כן זמן לכם מדי שלא אומר תן כדי יום הולך עד תודה בסדר איתך כי שאתה שלכם לדבר הבית
            אוהבת תהיה ילדים שלהם שזה בבית ביותר בגלל אותנו קשה צריכים הכל לראות כולם אמרתי אבא אמא אתכם לעזור
            יכולים אנשים חבר תגיד מת היית אלה אפשר איתי הן עשה היתה בך בדיוק בכל איתו ילד רע חייב אדם שוב אחר עליך
            האלה כמעט שהיא פשוט בה לבית אמרה בוקר טובה אוכל מהר בטוח מקווה אז לדעת ללמוד שאת אחת יפה אי גדול בטח
            חשבתי לאכול לקרוא לקנות שני אתן מן הזמן ראיתי כלום קרה רבים תוכל בי לומר אינו עלי בואי מדבר אכפת לכל
            אפילו לב לילה מכיר סליחה מספיק אח אישה אלוהים בתוך גברת דלת הגיע לעולם מצטער משטרה פחות קח בן ממני שנים
            דברים הדלת היטב מקום ב לצאת שלוש לשם מוכן עובד בואו במשך לזה מוקדם הבא שיש גר ידי לגמרי מיד מדוע מזה רב
            מבין רוצים לבוא לעבוד מאשר שלושה בזה אנא לתת נמצא העבודה היינו רצה מאוחר קרובות ידעתי מסוגל לקבל בא
            הילדים רואה כזה ללא עשיתי ביום הבעיה מספר מעולם עלינו הנהר יכולתי לעתים החיים הלך שלום חסר רציתי אדוני
            אן היי סוף דרך בדרך בכלל בני ליד חן בחור טעם ים"],
        'BN' => [WritingSystem::Bengali, 0.26, "আমি না আমার কি করে আপনি হয় এই করতে আছে তুমি ও এটা সে আমাকে একটি
            তিনি থেকে তার তোমার জন্য হবে আমাদের আপনার আমরা আর কী সাথে চাই একটা কিছু ছিল যে অনেক এখানে এখন ভালো নেই
            হয়ে হয়েছে পারে খুব এবং নয় তাকে কোথায় এক তারা সবাই করেছে গেছে কে হচ্ছে করো কথা কাছে করছে পারি কেন যা
            করুন তোমাকে সব কত আজ তাদের সঙ্গে করা কেউ আগে কিন্তু মধ্যে বাবা মানুষ কাজ ওটা ছিলেন আপনাকে এটি কোন ঠিক মা
            আবার মনে কোনো সময় বন্ধু এ ওই করেছি চায় যায় করেন টাকা যেতে পরে নিয়ে জানি যাবে একজন করি পছন্দ বলতে
            গাড়ি বাড়ি তখন পুলিশ বলে গেল করার করছি শুধু হলো করবে তাঁর তোমরা আছি এখনও দুই তা দিয়ে ছিলাম সেই হতে যদি
            যাও তাই শুরু দেখতে বড় জানে লোক নাম দিন কারণ কাল বলো রয়েছে শেষ সাহায্য তোমাদের তো দেখা চেষ্টা চলে আছেন
            করব ধন্যবাদ যাই উনি ছিলো পারেন উপর কখন সেখানে একটু করেছেন দেখে প্রথম বছর বেশি মতো এসেছে ছেলে বলল মেয়ে
            যখন অপেক্ষা তৈরি দিতে খেতে চিৎকার থাকে বন্ধ আপনারা আসছে কীভাবে পারো বলুন যাব সেটা দাও দিকে ফিরে বাইরে
            চাও ওখানে করবেন বুঝতে হলে উচিত নতুন বা বোন যাচ্ছি খাবার নই কিভাবে তাহলে বলেছে ভাই কখনো দেশ বলা এখনো
            ডাক্তার ফোন ব্যবহার হয়েছিল খুশি নিজের লাগে আরও ছোট তুই বাড়িতে বিশ্বাস আসে এত করলো চান দরকার পর
            প্রয়োজন মানুষের সকাল এর তোর ভুল ভুলে রাতে পানি বয়স সবচেয়ে হিসেবে আছো আসো খারাপ দয়া কিছুই তবে দেশের
            পারবে বিয়ে অন্য কেমন খায় মারা যাচ্ছে হয়নি করছেন খান চেয়ে থাকতে দাম বিভিন্ন বেশ ভয় হাত আগামীকাল আমিও
            এসব কাজে কারণে গান জিজ্ঞাসা পড়ে ব্যাথা সত্যিই আমায় ওরা করবো গতকাল গুরুত্বপূর্ণ ঘরে ছাড়া ছেড়ে ধরে
            পাওয়া পারছি পারবেন প্রায় বিষয় বিষয়ে ভেতরে যাওয়ার লাগবে সিনেমা অবস্থিত আসবে এমন ওর কম কর গত ঢাকা তিন
            দেশে নিতে নিন"],
    ];

    /**
     * Each language's words by the script they are written in.
     *
     * Serbian, Uzbek, and Kurdish appear twice because each is written in two scripts, and both
     * lists answer the one language, so the key names the list and the language is its first part.
     *
     * @return list<array{key: string, language: string, script: WritingSystem, share: float, words: list<string>}>
     */
    public function lists(): array
    {
        $lists = [];
        foreach (self::WORDS as $key => [$script, $share, $words]) {
            $lists[] = [
                'key' => $key,
                'language' => explode('_', $key)[0],
                'script' => $script,
                'share' => $share,
                'words' => preg_split('/\s+/u', trim($words), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            ];
        }

        return $lists;
    }
}
