import Navigation from '@/components/Navigation';
import HeroSection from '@/components/HeroSection';
import UpcomingEvents from '@/components/UpcomingEvents';
import HowBuyingWorks from '@/components/HowBuyingWorks';
import OrganiserBand from '@/components/OrganiserBand';
import Footer from '@/components/Footer';

/**
 * The home page reads as a place to buy a ticket, then — once — as a place to
 * sell one. The old order put three bands of organiser marketing, a pricing
 * table and a fee calculator between the visitor and the events.
 */
const Index = () => (
  <div className="min-h-screen bg-[#07071a]">
    <Navigation />
    <main>
      <HeroSection />
      <UpcomingEvents />
      <HowBuyingWorks />
      <OrganiserBand />
    </main>
    <Footer hideSellCta />
  </div>
);

export default Index;
