# Domains for Paymenter

Your customers look for a name, buy it, and have a page for everything a domain needs. You choose the registrar.

<!-- cover -->
![Domains for Paymenter: find it, pay it, keep it](art/cover.png)
<!-- /cover -->

- **Nine registrars:** Openprovider, INWX, Namecheap, Enom, Domain Name API, NameSilo, Dynadot, MyOrderBox (LogicBoxes, ResellerClub, NetEarthOne, Resell.biz) and Internet.bs. Or another one that you serve by hand: then the shop tells you what to do.
- **The customer's own Cloudflare.** With a token of theirs the domain moves into their account, its records come along first, and they still change them on the page of your shop.
- **Buys once.** Before an order is sent it is written down. If the answer gets lost, the shop looks whether the domain is there before it sends anything again.
- **Renews when it was paid,** and only then. The date in the shop follows the date of the registry.
- **Never deletes a domain.** Without a payment it simply ends at its end, and can be brought back until then.
- **Never sells at a loss without you.** If the registrar asks more than the customer pays, the order waits for your word.
- **Somebody was faster?** The customer chooses another name for the same money.
- **For game servers:** the customer chooses a server and a word, and `play.example.com` leads to it, the port of a Minecraft server included.
- **Moving here and moving away:** with the code of the old registrar, and with the code from the page. A customer who does not pay may still leave.
- **Many endings at once:** choose endings and your margin, and the products with their prices are made for you.
- In seven languages, in the colours of your shop.

<!-- pictures -->
## In pictures

### Find a domain

People type a name and see every ending you sell, with its price.

![The page to find a domain](art/page.webp)

### The domains of a customer

Where each one stands, until when it is registered, and who it belongs to.

![My domains with their states](art/mine.webp)

### Records, also in the customer's own Cloudflare

The website hides behind Cloudflare, the game server does not. Both are changed here.

![The records of a domain that lies in the Cloudflare account of the customer](art/cloud.webp)

### Endings and prices

Choose what you sell. What an ending costs you stands beside what is left for you.

![The list of endings](art/endings.webp)

### Every name in one list

Registered, waiting for a code, or taken by somebody faster.

![The list of domains in the admin area](art/names.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The same page in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The same page on a phone">

<!-- /pictures -->

## Install

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install domains` on the command line. By hand:
<!-- /way -->

1. Put the folder `BloxentDomains` into `extensions/Servers` of your Paymenter (1.6 or newer, PHP 8.3 or newer), or upload the zip in the admin area.
2. Admin area, Servers, new server, Domains. Choose the registrar and enter the access. Begin with "Test account".
3. Admin area, Domains, Endings, "Make many products".
4. The search is at `/domains`.

## What each registrar can do

| | Records on the page | Code to move away | Renewal by the registrar itself | Prices for "Make many products" |
|---|---|---|---|---|
| Openprovider | all | on the page | is turned off | yes |
| INWX | all | on the page | is turned off | yes |
| Namecheap | all but SRV | you send it yourself | turn it off yourself, the shop tells you | yes |
| Enom | A, AAAA, CNAME, MX, TXT | goes to the owner by mail | is turned off | yes |
| Domain Name API | all | on the page | is turned off | yes |
| NameSilo | all but NS | goes to the owner by mail | is turned off | yes |
| Dynadot | A, AAAA, CNAME, MX, TXT, all others stay as they are | on the page | is turned off | yes |
| MyOrderBox | at the registrar, or in Cloudflare | on the page | was never on | you type them in |
| Internet.bs | at the registrar, or in Cloudflare | on the page | turn it off yourself | you type them in |

Without SRV records a Minecraft address needs the port 25565. Most registrars only answer when you have allowed the address of your shop in your account there.

## Cloudflare

The customer makes a token at Cloudflare (My Profile, API Tokens) with the rights "Zone: Edit" and "DNS: Edit". Then your shop

1. sets the domain up in their account, or finds it there,
2. takes the records along that are not there yet,
3. and only then changes the name servers at the registrar.

The token is kept encrypted, is never shown again, does not go over to another customer with the service, and is deleted when the service ends. One press brings the old name servers back. You can turn the whole thing off in the settings.

## Good to know

- The registries want the real name and address of the owner. They are kept encrypted in your shop and go only to the registrar.
- Some endings want more, such as a number of the person or a proof of a country (`.us`, `.ca`, `.es`, `.it` and others). "Make many products" asks the registrar, or uses a list where a registrar has no such question, and keeps these products hidden. `.it` and other endings where a registry only sometimes asks for more should be tried first.
- Names with a price of their own (premium) are shown, but not sold.
- One service is one domain, and its price has to repeat every one or more years.

## What was tried

408 checks run in a real Paymenter against pretended registrars and a pretended Cloudflare: buying, lost answers, no credit, taken names, renewals, moving, records, rights and the pages. The answers follow the public papers of each company. The sites of Dynadot, MyOrderBox and Internet.bs could not be read by our tools, so these three follow what open programs for them show. **No real account of a registrar and no real Cloudflare token was tried yet, and no real domain was bought.** Begin with the test account of your registrar, then with one cheap name, and tell us how it went.

Bloxent by [Zrzur](https://zrzur.com). Not made or supported by the registrars or Paymenter.
