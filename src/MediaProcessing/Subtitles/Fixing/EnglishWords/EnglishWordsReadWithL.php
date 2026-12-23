<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Fixing\EnglishWords;

use App\MediaProcessing\Subtitles\Fixing\OcrMisreadings;

/**
 * The English words that tell a small L read for a capital I from a word or a name, for the repairs
 * of {@see OcrMisreadings}: lnspector is Inspector, because Inspector is a word that starts with I,
 * and lwant is I want, because want is a word that follows I, while a name such as lwabe is neither.
 *
 * Both lists are cut from the American English word list of SCOWL, as Debian's wamerican package
 * 2020.12.07 holds it, whose license THIRD-PARTY-NOTICES.txt prints. A word is here when 400,000
 * typed English subtitle lines hold it, and when what the misreading writes is no English word of its
 * own, as lam and lever are. A word of the second list stands after I in those lines at least twice,
 * and one that starts with a vowel is left out where its misreading is one letter from a word, as
 * lonly is from lonely, because a person may have typed that word wrong. Each list stands as the
 * alternatives of a pattern. The class has a folder of its own because the license of its words is not
 * that of the code around it, and deploy/debian/copyright names that license by the folder.
 */
final class EnglishWordsReadWithL
{
    /** What follows the I of each word that starts with one. */
    public const string WORDS_WITH_I = ''
        . 'ce|ceberg|cebergs|cebox|cecap|celand|cicle|cing|con|cy|dea|deal|dealist|deally|deals|deas|dentical|dentification|dentified|dentifies|dentify|'
        . 'dentities|dentity|deology|diocy|diom|diomatic|diot|diotic|diotically|diots|dle|dleness|dler|dlers|dly|dol|dols|f|gnacio|gnite|gnited|gnition|gnoramus|'
        . 'gnorance|gnorant|gnore|gnored|gnoring|gor|liad|llegal|llegally|llegitimate|llinois|lliterate|llness|llogical|lluminate|lluminated|lluminates|llusion|'
        . 'llusions|llustrated|llustrious|mage|mages|maginary|magination|maginations|maginative|magine|magined|magines|magining|mbalances|mbecile|mbeciles|'
        . 'mbecility|mbibed|mitate|mitating|mitation|mmaculate|mmaterial|mmature|mmeasurable|mmeasurably|mmediate|mmediately|mmemorial|mmensely|mmersed|'
        . 'mmigration|mmodest|mmoral|mmorality|mmortal|mmortality|mmovable|mmune|mmunity|mpact|mpaired|mpaled|mpartial|mpartiality|mpasse|mpatient|mpeccable|'
        . 'mpede|mpelled|mpenetrable|mperative|mperial|mpersonated|mpersonating|mpertinence|mpertinent|mpervious|mpetuous|mplacable|mplanted|mplicate|mplicated|'
        . 'mplicating|mplications|mplied|mplies|mply|mportance|mportant|mportantly|mported|mpose|mposed|mposing|mposition|mpossibility|mpossible|mposter|mpostor|'
        . 'mpotence|mpotent|mpound|mpounded|mpress|mpressed|mpressing|mpression|mpressions|mpressive|mprisoned|mprisonment|mprobable|mproper|mproperly|mprove|'
        . 'mproved|mprovement|mprovements|mproves|mproving|mprovise|mpudence|mpulse|mpulses|mpure|n|nability|naccessibility|nappropriate|nborn|ncalculable|'
        . 'ncandescent|ncapable|ncapacitated|ncendiary|ncense|nch|nches|nchon|ncident|ncidentally|ncidents|nciting|ncline|nclined|nclude|ncluded|ncludes|'
        . 'ncluding|ncognito|ncoherently|ncome|ncommunicado|ncomparable|ncompatible|ncompetent|ncompetents|ncomplete|ncomprehensible|nconclusive|nconsiderate|'
        . 'nconsistency|nconsolable|ncontrovertible|nconvenience|nconvenienced|nconveniences|nconvenient|ncorporated|ncorrectly|ncrease|ncreased|ncreases|'
        . 'ncreasing|ncreasingly|ncredible|ncredibly|ncriminate|ncriminating|ncubator|ncubus|ncumbent|ncurring|ndebted|ndecency|ndecent|ndeed|ndefinable|'
        . 'ndefinite|ndefinitely|ndelicate|ndemnity|ndentation|ndents|ndenture|ndentured|ndependence|ndependent|ndependently|ndescribable|ndestructible|ndex|'
        . 'ndexed|ndia|ndian|ndiana|ndianapolis|ndians|ndicate|ndicated|ndicates|ndicating|ndication|ndications|ndicator|ndicted|ndictment|ndifference|'
        . 'ndifferent|ndigenous|ndigestion|ndignant|ndignity|ndiscreet|ndiscriminately|ndispensable|ndisposed|ndissoluble|ndistinct|ndividual|ndividualist|'
        . 'ndividually|ndividuals|ndivisible|ndolence|nduce|nducement|nduction|ndulge|ndulgence|ndulging|ndustrial|ndustrialist|ndustry|nept|neptitude|nertia|'
        . 'nescapable|nevitable|nexcusable|nexorably|nexpensive|nexperienced|nextricably|nez|nfamous|nfancy|nfant|nfantile|nfantry|nfected|nfection|nfernal|'
        . 'nfidelity|nfidels|nfield|nfiltration|nfiltrator|nfinite|nfinitely|nfinity|nfirmary|nflamed|nflates|nflation|nflict|nflicted|nflicting|nflicts|'
        . 'nfluence|nfluenced|nfluences|nfluencing|nfluential|nfo|nform|nformal|nformant|nformation|nformed|nformer|nformers|nforming|nforms|nfraction|'
        . 'nfuriating|nfused|ngenious|ngenuous|ngested|ngestion|ngrate|ngratitude|ngredient|ngredients|nhabit|nhabitant|nhabitants|nhale|nherit|nheritance|'
        . 'nherited|nheriting|nhibit|nhibited|nhibitions|nhuman|niquity|nitial|nitials|nitiate|nitiation|nitiative|nject|njection|njections|njunction|njured|'
        . 'njuries|njuring|njury|njustice|nk|nland|nlet|nmates|nn|nnate|nner|nnermost|nning|nnkeeper|nnocence|nnocent|nns|noffensive|noperable|nput|nquire|'
        . 'nquiries|nquiring|nquiry|nquisition|nquisitive|nsane|nsanely|nsanity|nsatiable|nscribed|nscription|nsect|nsecticide|nsecticides|nsects|nsensible|'
        . 'nseparable|nsert|nserting|nshore|nside|nsides|nsignia|nsignificant|nsincere|nsinuates|nsinuation|nsinuations|nsist|nsisted|nsistent|nsisting|nsists|'
        . 'nsolence|nsolent|nspect|nspected|nspecting|nspection|nspections|nspector|nspiration|nspire|nspired|nspiring|nstability|nstall|nstallation|'
        . 'nstallations|nstalled|nstalling|nstallment|nstallments|nstalment|nstalments|nstance|nstant|nstantaneous|nstantly|nstead|nstigated|nstigating|nstill|'
        . 'nstinct|nstinctive|nstincts|nstitute|nstituted|nstitution|nstitutions|nstruct|nstructed|nstruction|nstructions|nstructive|nstructor|nstructs|'
        . 'nstrument|nstruments|nsubordinate|nsubordination|nsufficient|nsulated|nsulation|nsult|nsulted|nsulting|nsults|nsurance|nsure|nsured|nsurmountable|'
        . 'ntact|ntangible|ntegrate|ntegrating|ntegrity|ntellect|ntellectual|ntelligence|ntelligent|ntelligibly|ntend|ntended|ntends|ntense|ntensely|ntensified|'
        . 'ntensify|ntensity|ntensive|ntent|ntention|ntentionally|ntentions|ntercept|ntercepted|nterception|nterceptor|nterchange|ntercom|ntercontinental|'
        . 'ntercourse|nterest|nterested|nteresting|nterests|nterfere|nterfered|nterference|nterfering|nterim|nterior|nterlace|nterlaces|nterlock|nterlude|'
        . 'ntermarry|ntermediaries|nterminably|ntermission|ntern|nternal|nternally|nternational|nternationally|nternet|nternist|nterpose|nterpret|nterpretation|'
        . 'nterpreted|nterpreter|nterprets|nterred|nterrogate|nterrogated|nterrogating|nterrogation|nterrupt|nterrupted|nterrupting|nterruption|ntersection|'
        . 'ntertwined|nterval|ntervals|ntervene|nterview|nterviewed|ntimacy|ntimate|ntimidate|ntimidation|nto|ntolerable|ntoned|ntoxicated|ntoxicates|'
        . 'ntoxicating|ntoxication|ntravenous|ntrepid|ntricacies|ntricate|ntrigue|ntriguing|ntro|ntroduce|ntroduced|ntroducing|ntroduction|ntrude|ntruder|'
        . 'ntruders|ntruding|ntrusion|ntuition|ntuitive|nvade|nvaded|nvader|nvaders|nvades|nvading|nvalid|nvalided|nvariably|nvasion|nvent|nvented|nventing|'
        . 'nvention|nventions|nventor|nventory|nvertebrates|nvest|nvested|nvestigate|nvestigated|nvestigates|nvestigating|nvestigation|nvestigations|nvestigator|'
        . 'nvestigators|nvestment|nvestments|nvestor|nvestors|nvincibility|nvincible|nvisible|nvisibly|nvitation|nvitations|nvite|nvited|nvites|nviting|nvoice|'
        . 'nvoices|nvolve|nvolved|nvolving|nward|odine|onian|owa|reland|rene|rish|rishman|ron|ronclad|roning|rons|rony|rrational|rrefutable|rregular|rrelevant|'
        . 'rremediably|rreparable|rreplaceable|rreproachable|rresistible|rresponsible|rreverent|rrigation|rritable|rritate|rritated|rritates|rritating|s|sabel|'
        . 'sis|sland|slands|sle|sles|solate|solated|solates|solation|solde|sotope|sotopes|ssue|ssued|ssues|stanbul|suzu|t|talian|talians|taly|tching|tchy|tem|'
        . 'temize|tems|thaca|ts|tself|van|vory|vy';

    /** The words that stand after the word I. */
    public const string AFTER_I = ''
        . 'absolutely|accept|accepted|accomplished|administer|admire|admit|admitted|adore|advise|agree|allowed|almost|already|always|answer|answered|anyway|'
        . 'apologize|appear|applaud|applied|appoint|appreciate|approach|approve|ardently|arrive|arrived|associate|assume|assure|attacked|await|awoke|bailed|bar|'
        . 'barely|bargain|bark|barreled|bathe|be|beat|became|become|been|beg|began|begin|believe|believed|belong|belonged|bet|betrayed|better|bid|blame|bluffed|'
        . 'bore|borrow|borrowed|bought|bow|branded|break|breathe|brewed|bring|broke|brought|build|built|buried|burn|burned|burnt|buy|call|called|came|can|cannot|'
        . 'care|carried|carry|catch|caught|caused|celebrated|certainly|change|changed|chase|cheat|cheated|check|checked|chose|clean|cleaned|climb|close|closed|'
        . 'coached|collect|collected|come|coming|command|commit|completely|concede|confess|congratulate|consider|considered|continue|continued|convinced|could|'
        . 'count|counted|covered|crash|create|creep|cried|cross|crossed|cut|dare|decide|decided|declare|delivered|demand|demurred|deserted|deserve|desire|'
        . 'despise|detest|detoured|did|die|died|dig|direct|discussed|dislike|disliked|distinctly|disturb|divorce|do|doing|don|done|double|doubt|drag|drank|draw|'
        . 'dream|drew|drink|drive|drop|dropped|drove|elevate|embroidered|emptied|enjoy|enjoyed|entrust|escape|escaped|evacuated|evoked|expect|expected|'
        . 'experienced|explained|express|faced|fail|failed|fall|fancied|fancy|fear|feared|feel|fell|felt|fight|figure|figured|finally|find|finish|finished|first|'
        . 'fit|fix|fixed|flew|flipped|fold|follow|followed|foolish|forbid|forced|forget|forgot|formally|fought|found|free|fulfilled|funded|gather|gave|get|give|'
        . 'glad|gladly|go|going|gonna|got|gotta|graduated|grew|grow|grown|guarantee|guess|guessed|had|hand|handed|handle|handled|hang|happen|happened|hardly|'
        . 'hate|hated|have|headed|headlined|hear|heard|held|help|helped|here|hereby|herewith|hid|hired|hit|hitched|hitchhiked|hocked|hold|honestly|hope|hoped|'
        . 'hung|hungry|hurried|hurt|identified|imagine|imagined|immediately|impersonated|informed|inherited|inquire|insist|insisted|interrupting|intoned|'
        . 'introduce|invented|invite|invited|join|joined|jolly|jot|jumped|just|keep|kept|kill|killed|kiss|kissed|knew|knocked|know|laid|land|landed|late|laugh|'
        . 'lay|learn|learned|learnt|leave|led|left|lent|let|lie|lied|lifted|light|like|liked|listen|listened|live|lived|loaded|loathe|long|longed|look|looked|'
        . 'lose|lost|louse|love|loved|lying|made|make|managed|married|marry|may|mean|meant|measured|meet|memorized|mention|mentioned|merely|met|might|mind|miss|'
        . 'missed|most|move|moved|must|myself|name|nearly|need|needed|never|no|not|notice|noticed|now|object|objected|offered|opened|ordered|ought|overheard|'
        . 'overlooked|paid|pardon|pass|passed|pay|persuade|persuaded|phoned|pick|picked|pictured|place|plan|planned|play|played|please|practically|pray|prayed|'
        . 'prefer|prepare|prepared|prescribe|present|presented|preserve|press|presume|pretend|prevented|probably|promise|promised|propose|protest|prove|proved|'
        . 'publish|pull|pulled|punched|push|put|questioned|quit|quite|quitted|quoted|raise|raised|ran|rather|read|realize|realized|really|recall|receive|'
        . 'received|recently|reckon|recognize|recognized|refer|refuse|register|regret|reject|rely|remain|remember|remembered|remind|rented|repeat|repent|reply|'
        . 'reported|represent|represented|request|rescued|resent|resigned|respect|rest|return|returned|ride|right|ring|risk|roamed|robbed|rode|roll|romanced|'
        . 'roped|rose|ruined|rule|run|rush|rushed|said|sail|salute|save|saved|saw|say|saying|says|scored|screwed|searched|see|seen|sell|send|sensed|sent|'
        . 'seriously|serve|served|set|settle|settled|shake|shall|sharpened|shoot|shot|should|shout|shoved|show|showed|sign|signed|simply|sincerely|sinned|sit|'
        . 'slap|sleep|slept|slip|slipped|smell|smile|smoke|snagged|snuck|so|socked|sold|sometimes|soon|spawned|speak|spend|spent|spit|splurged|spoke|spotted|'
        . 'sprinkled|spurred|stand|starred|start|started|stay|stayed|steal|steer|step|stepped|stick|still|stole|stood|stop|stopped|strip|stroll|strongly|struck|'
        . 'studied|subjected|submit|succeed|suddenly|suffer|suggest|summoned|supplied|suppose|supposed|sure|surely|surrender|suspect|suspected|swallowed|swam|'
        . 'swear|swore|sympathize|take|taking|talk|talked|talking|taught|teach|tell|tested|testify|thank|think|thinking|though|thought|threw|throw|to|told|too|'
        . 'took|tooted|tore|touch|traded|transfer|transmit|treat|tried|trip|truly|trust|trusted|try|turn|turned|twirl|understand|understood|unzip|urgently|'
        . 'usually|visit|visited|volunteered|wait|waited|wake|walk|walked|wandered|wanna|want|wanted|warn|warned|was|wash|washed|watch|watched|wear|welcome|went|'
        . 'were|will|win|wiped|wired|wish|with|withdraw|witnessed|woke|won|wonder|wondered|work|worked|worry|worship|would|wounded|wreck|write|wrong|wrote|'
        . 'yawned|yield';
}
